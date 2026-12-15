<?php

declare(strict_types=1);

namespace formflow;

final class CurlWebhookNotifier implements WebhookNotifierInterface
{
    private const MAX_ATTEMPTS = 2;

    private readonly WebhookTransportInterface $transport;

    public function __construct(
        private readonly ?string $discordUrl,
        private readonly ?string $slackUrl,
        private readonly ?string $genericWebhookUrl = null,
        private readonly ?string $telegramBotToken = null,
        private readonly ?string $telegramChatId = null,
        private readonly ?WebhookDeliveryRepositoryInterface $deliveries = null,
        ?WebhookTransportInterface $transport = null,
        private readonly bool $defer = false
    ) {
        $this->transport = $transport ?? CurlWebhookTransport::fromEnvironment();
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string>|null $channels
     * @param array<string, string> $overrides
     */
    public function notify(string $formId, array $fields, ?array $channels = null, array $overrides = []): void
    {
        $summary = $this->summary($formId, $fields);
        $selectedChannels = array_fill_keys($channels ?? [], true);
        $discordUrl = $this->overrideValue($overrides, 'discord_webhook_url') ?? $this->discordUrl;
        $slackUrl = $this->overrideValue($overrides, 'slack_webhook_url') ?? $this->slackUrl;
        $genericWebhookUrl = $this->overrideValue($overrides, 'generic_webhook_url') ?? $this->genericWebhookUrl;
        $telegramBotToken = $this->overrideValue($overrides, 'telegram_bot_token') ?? $this->telegramBotToken;
        $telegramChatId = $this->overrideValue($overrides, 'telegram_chat_id') ?? $this->telegramChatId;

        if ($this->isSelected('discord', $selectedChannels) && $this->hasValue($discordUrl)) {
            $this->deliver($formId, 'discord', $discordUrl, ['content' => $summary]);
        }

        if ($this->isSelected('slack', $selectedChannels) && $this->hasValue($slackUrl)) {
            $this->deliver($formId, 'slack', $slackUrl, ['text' => $summary]);
        }

        if ($this->isSelected('generic', $selectedChannels) && $this->hasValue($genericWebhookUrl)) {
            $this->deliver($formId, 'generic', $genericWebhookUrl, [
                'form_id' => $formId,
                'fields' => $fields,
            ]);
        }

        if (
            $this->isSelected('telegram', $selectedChannels)
            &&
            $telegramBotToken !== null
            && $telegramBotToken !== ''
            && $telegramChatId !== null
            && $telegramChatId !== ''
        ) {
            $this->deliver(
                $formId,
                'telegram',
                'https://api.telegram.org/bot' . rawurlencode($telegramBotToken) . '/sendMessage',
                ['chat_id' => $telegramChatId, 'text' => $summary]
            );
        }
    }

    /** @param array<string, mixed> $fields */
    private function summary(string $formId, array $fields): string
    {
        $lines = ['New formflow submission: ' . $formId];

        foreach (array_slice(SubmissionPayloadFormatter::displayFields($fields), 0, 8, true) as $key => $value) {
            $lines[] = ucfirst(str_replace('_', ' ', (string) $key)) . ': ' . mb_substr($value, 0, 240);
        }

        return implode(PHP_EOL, $lines);
    }

    /** @param array<string, true> $selectedChannels */
    private function isSelected(string $channel, array $selectedChannels): bool
    {
        return isset($selectedChannels[$channel]);
    }

    private function hasValue(?string $value): bool
    {
        return $value !== null && $value !== '';
    }

    /** @param array<string, mixed> $overrides */
    private function overrideValue(array $overrides, string $key): ?string
    {
        $value = trim((string) ($overrides[$key] ?? ''));

        return $value !== '' ? $value : null;
    }

    /** @param array<string, mixed> $payload */
    private function deliver(string $formId, string $channel, string $url, array $payload): void
    {
        if ($this->defer) {
            $this->deliveries?->enqueue($formId, $channel, $url, $payload);
            return;
        }

        $error = null;
        $deliveryId = 'ff-' . bin2hex(random_bytes(16));
        $attempts = 0;

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $attempts = $attempt;
            try {
                $result = $this->transport instanceof DetailedWebhookTransportInterface
                    ? $this->transport->deliver($url, $payload, $deliveryId)
                    : new WebhookTransportResult($this->transport->postJson($url, $payload));
                $error = $result->error;
            } catch (\Throwable $exception) {
                $error = $exception->getMessage();
                $result = new WebhookTransportResult($error);
            }

            if ($error === null) {
                $this->deliveries?->record($formId, $channel, 'sent', $attempt, null, $url, $payload);
                return;
            }

            // A synchronous request cannot wait minutes or hours. Leave a failed
            // log for explicit replay instead of retrying ahead of receiver advice.
            if (!$result->retryable || ($result->retryAfterSeconds ?? 0) > 0) {
                break;
            }

            if ($attempt < self::MAX_ATTEMPTS) {
                usleep($attempt * 200000);
            }
        }

        $this->deliveries?->record($formId, $channel, 'failed', $attempts, $error, $url, $payload);
    }

}
