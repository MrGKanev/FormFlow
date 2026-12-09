<?php

declare(strict_types=1);

namespace formflow\Admin;

use formflow\AdminAuth;
use formflow\AuditLogRepositoryInterface;
use formflow\ExportConfig;
use formflow\FormConfigRepositoryInterface;
use formflow\FormExportService;
use formflow\GitExportSync;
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
        private readonly AdminViewRenderer $renderer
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
                    $config = ExportConfig::normalize($input);
                    $form = $this->forms[$formId];
                    $form['export'] = $config;
                    $this->formRepository->update($formId, $form);
                    $message = 'Export settings saved.';
                } elseif ($action === 'preview') {
                    $preview = $service->preview($formId, $config);
                } elseif ($action === 'test') {
                    (new GitExportSync($this->root))->test($config);
                    $message = 'Repository and branch are readable. Write access is checked during synchronization.';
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
        ], 'Export & Synchronization')];
    }
}
