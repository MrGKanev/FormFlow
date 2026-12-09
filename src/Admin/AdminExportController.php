<?php

declare(strict_types=1);

namespace formflow\Admin;

use formflow\AdminAuth;
use formflow\AuditLogRepositoryInterface;
use formflow\ExportConfig;
use formflow\ExportDelivery;
use formflow\FormConfigRepositoryInterface;
use formflow\FormExportService;
use formflow\SubmissionApprovalRepositoryInterface;
use formflow\SubmissionRepositoryInterface;
use InvalidArgumentException;
use Throwable;

final class AdminExportController
{
    /** @param array<string, array<string, mixed>> $forms */
    public function __construct(
        private readonly array $forms,
        private readonly FormConfigRepositoryInterface $formRepository,
        private readonly SubmissionRepositoryInterface $submissions,
        private readonly string $root,
        private readonly ?AuditLogRepositoryInterface $auditLog,
        private readonly AdminAuth $auth,
        private readonly AdminViewRenderer $renderer,
        private readonly ?ExportDelivery $delivery = null
    ) {
    }

    /** @return array<string, mixed> */
    public function handle(string $formId): array
    {
        if (!isset($this->forms[$formId])) {
            return ['status' => 404, 'body' => '<h1>Form not found</h1>'];
        }
        if (!$this->submissions instanceof SubmissionApprovalRepositoryInterface) {
            return ['status' => 503, 'body' => '<h1>Exports unavailable</h1>'];
        }
        $service = new FormExportService($this->root, $this->submissions);
        $config = ExportConfig::normalize($this->forms[$formId]['export'] ?? null);
        $error = null;
        $message = null;
        $preview = null;
        $code = 200;
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $token = $_POST['csrf_token'] ?? '';
            if (!is_string($token) || empty($_SESSION['csrf_token']) || !hash_equals((string) $_SESSION['csrf_token'], $token)) {
                return ['status' => 419, 'body' => '<h1>Invalid CSRF token.</h1>'];
            }
            try {
                $action = $_POST['action'] ?? '';
                if ($action === 'save') {
                    $input = $_POST['export'] ?? null;
                    if (!is_array($input) || !is_string($input['fields'] ?? null)) {
                        throw new InvalidArgumentException('Invalid export settings.');
                    }
                    $input['fields'] = preg_split('/[\r\n,]+/', trim($input['fields']), flags: PREG_SPLIT_NO_EMPTY) ?: [];
                    $input['fields'] = array_map('trim', $input['fields']);
                    foreach (['mapping', 'filters', 'destinations'] as $setting) {
                        if (!is_string($input[$setting] ?? '')) {
                            throw new InvalidArgumentException('Mapping, filters and outputs must be text.');
                        }
                    }
                    $input['mapping'] = $this->rules($input['mapping'] ?? '', 'mapping');
                    $input['filters'] = $this->rules($input['filters'] ?? '', 'filters');
                    $input['destinations'] = $this->rules($input['destinations'] ?? '', 'destinations');
                    $input['triggers'] = $input['triggers'] ?? (isset($input['options_controlled']) ? [] : $config['triggers']);
                    $input['metadata'] = isset($input['options_controlled']) ? !empty($input['metadata']) : $config['metadata'];
                    $deliveries = $input['deliveries'] ?? [];
                    if (!is_array($deliveries) || count($deliveries) > 14) {
                        throw new InvalidArgumentException('Invalid delivery destinations.');
                    }
                    $input['deliveries'] = [];
                    foreach ($deliveries as $destination) {
                        if (!is_array($destination)) {
                            throw new InvalidArgumentException('Invalid delivery destination.');
                        }
                        if (!empty($destination['enabled'])) {
                            $input['deliveries'][] = $destination;
                        }
                    }
                    $config = ExportConfig::normalize($input);
                    $form = $this->forms[$formId];
                    $form['export'] = $config;
                    $this->formRepository->update($formId, $form);
                    $message = 'Export settings saved.';
                } elseif ($action === 'preview') {
                    $preview = $service->preview($formId, $config);
                } elseif ($action === 'test') {
                    $targets = $config['deliveries'];
                    if ($config['repository'] !== '') {
                        array_unshift($targets, ['type' => 'git'] + array_intersect_key($config, array_flip(['repository', 'branch', 'target_directory', 'username', 'token_env', 'commit_message'])));
                    }
                    if ($targets === []) {
                        throw new InvalidArgumentException('Configure a repository or delivery destination before testing connections.');
                    }
                    $delivery = $this->delivery ?? new ExportDelivery($this->root);
                    $messages = [];
                    foreach ($targets as $target) {
                        $messages[] = $delivery->test($target);
                    }
                    $message = implode(' ', $messages);
                } elseif ($action === 'export' || $action === 'sync') {
                    $result = $service->run($formId, $config, $action === 'sync');
                    $message = 'Result: ' . $result['result'] . '.';
                    if ($result['result'] === 'failed') {
                        throw new \RuntimeException('Export or synchronization failed. See retry status below.');
                    }
                } else {
                    throw new InvalidArgumentException('Unknown export action.');
                }
                $this->auditLog?->record($this->auth->username(), 'form.export.' . $action, 'Ran export action for form ' . $formId . '.');
            } catch (InvalidArgumentException $exception) {
                $error = $exception->getMessage();
                $code = 422;
            } catch (Throwable) {
                $error = 'Export operation failed. Check storage permissions, Git access and server configuration.';
                $code = 422;
            }
        } elseif ($_SERVER['REQUEST_METHOD'] !== 'GET') {
            return ['status' => 405, 'body' => '<h1>Method not allowed</h1>'];
        }
        return ['status' => $code, 'body' => $this->renderer->render('exports', [
            'formId' => $formId, 'config' => $config, 'state' => $service->status($formId),
            'error' => $error, 'message' => $message, 'preview' => $preview,
            'csrfToken' => (string) $_SESSION['csrf_token'],
            'versions' => (new \formflow\ExportVersions($this->root))->all($formId),
        ], 'Export & Synchronization')];
    }
    /** @return array<mixed> */
    private function rules(string $text, string $setting): array
    {
        $lines = preg_split('/\R/', $text, flags: PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($lines) > 100 || strlen($text) > 100000) {
            throw new InvalidArgumentException('Too many export rules.');
        }
        $result = [];
        foreach ($lines as $line) {
            $parts = array_map('trim', explode('|', $line, $setting === 'filters' ? 3 : 2));
            if (count($parts) !== ($setting === 'filters' ? 3 : 2)) {
                throw new InvalidArgumentException('Use the displayed pipe-separated syntax for export rules.');
            }
            if ($setting === 'mapping') {
                if (isset($result[$parts[0]])) {
                    throw new InvalidArgumentException('Duplicate field mapping.');
                }
                $result[$parts[0]] = $parts[1];
            } elseif ($setting === 'destinations') {
                $result[] = ['format' => $parts[0], 'filename' => $parts[1]];
            } else {
                $result[] = ['field' => $parts[0], 'operator' => $parts[1], 'value' => $parts[2]];
            }
        }
        return $result;
    }

}
