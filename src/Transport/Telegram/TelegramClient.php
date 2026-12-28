<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Telegram;

use Cake\Http\Client;
use Cake\Http\Client\FormData;
use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Transport\Contract\AttachmentRef;
use Crustum\AiInteraction\Transport\Contract\ChannelRef;
use Crustum\AiInteraction\Transport\Contract\OutboundAttachment;
use Crustum\AiInteraction\Transport\Contract\OutboundMessage;
use Crustum\AiInteraction\Transport\Contract\SentRef;
use Crustum\AiInteraction\Transport\Contract\SupportsAttachments;
use Crustum\AiInteraction\Transport\Contract\SupportsChannels;
use Crustum\AiInteraction\Transport\Contract\SupportsReactions;
use Crustum\AiInteraction\Transport\Contract\SupportsStatuses;
use Crustum\AiInteraction\Transport\Contract\Target;
use Crustum\AiInteraction\Transport\Contract\TransportInterface;
use Crustum\AiInteraction\Transport\Telegram\Format\Keyboard;
use Crustum\AiInteraction\Transport\Telegram\Format\MarkdownV2;
use Crustum\AiInteraction\Transport\Telegram\Format\RichMessage;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Telegram Bot API client.
 *
 * Merges AiDialog TelegramDriver HTTP paths (`api`, `apiWithFile`) with the
 * Panifex Bot API client (`HttpTelegramApi::call`): a single JSON path with
 * one inline rate-limit retry, token scrubbing on every failure, and the
 * 409 conflicting-poller error preserved from the Panifex side.
 *
 * Plain `send`/`edit` map neutral messages: cards go through the rich
 * message payload with an inline-keyboard fallback, text goes as plain
 * text. Markdown strings use `sendMarkdown` (MarkdownV2 with a plain-text
 * fallback) and agent HTML uses `sendHtml` (the streaming-safe default).
 */
final class TelegramClient implements TransportInterface, SupportsAttachments, SupportsChannels, SupportsReactions, SupportsStatuses
{
    /**
     * Webhook update types the parser understands.
     *
     * @var list<string>
     */
    public const array UPDATES = ['message', 'edited_message', 'channel_post', 'edited_channel_post', 'callback_query', 'message_reaction'];

    /**
     * Fallback retry delay in seconds.
     *
     * @var int
     */
    public const int RATE_LIMIT_FALLBACK = 60;

    /**
     * Bot API base URL.
     *
     * @var string
     */
    protected const string API_BASE = 'https://api.telegram.org';

    /**
     * Create a new Telegram client.
     *
     * @param string $botToken Bot token from @BotFather
     * @param \Cake\Http\Client|null $http Platform HTTP client
     * @param int $timeout Default request timeout in seconds
     * @param int $rateLimitWaitMax Maximum flood delay waited out inline
     */
    public function __construct(
        protected string $botToken,
        protected ?Client $http = null,
        protected int $timeout = 30,
        protected int $rateLimitWaitMax = 5,
    ) {
    }

    /**
     * Send a message to a target.
     *
     * Cards render as rich messages with an inline-keyboard fallback;
     * attachments send with the text as caption; anything else is plain text
     * with no parse mode.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param \Crustum\AiInteraction\Transport\Contract\OutboundMessage $message Outbound message.
     * @return \Crustum\AiInteraction\Transport\Contract\SentRef Sent message handle.
     */
    public function send(Target $target, OutboundMessage $message): SentRef
    {
        if ($message->card instanceof Card) {
            return $this->sendCard($target, $message->card);
        }

        if ($message->attachments !== []) {
            return $this->sendAttachment($target, $message->attachments[0], $message->text);
        }

        $result = $this->call('sendMessage', [...$this->target($target), 'text' => $message->text ?? '']);

        return new SentRef((string)($result['message_id'] ?? ''), $result);
    }

    /**
     * Edit a previously sent message.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string $messageId Platform message handle.
     * @param \Crustum\AiInteraction\Transport\Contract\OutboundMessage $message Replacement message.
     * @return void
     */
    public function edit(Target $target, string $messageId, OutboundMessage $message): void
    {
        if ($message->card instanceof Card) {
            $this->editCard($target, $messageId, $message->card);

            return;
        }

        $this->apiWithMarkdown('editMessageText', [
            ...$this->messageTarget($target, $messageId),
            'text' => $message->text ?? '',
        ]);
    }

    /**
     * Delete a previously sent message.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string $messageId Platform message handle.
     * @return void
     */
    public function delete(Target $target, string $messageId): void
    {
        $this->call('deleteMessage', $this->messageTarget($target, $messageId));
    }

    /**
     * Send MarkdownV2 text with a plain-text fallback.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string $markdown Markdown source.
     * @return \Crustum\AiInteraction\Transport\Contract\SentRef Sent message handle.
     */
    public function sendMarkdown(Target $target, string $markdown): SentRef
    {
        $result = $this->apiWithMarkdown(
            'sendMessage',
            [...$this->target($target), 'text' => MarkdownV2::render($markdown), 'parse_mode' => 'MarkdownV2'],
            $markdown,
        );

        return new SentRef((string)($result['message_id'] ?? ''), $result);
    }

    /**
     * Edit a message with MarkdownV2 text and a plain-text fallback.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string $messageId Platform message handle.
     * @param string $markdown Markdown source.
     * @return void
     */
    public function editMarkdown(Target $target, string $messageId, string $markdown): void
    {
        $this->apiWithMarkdown(
            'editMessageText',
            [...$this->messageTarget($target, $messageId), 'text' => MarkdownV2::render($markdown), 'parse_mode' => 'MarkdownV2'],
            $markdown,
        );
    }

    /**
     * Send Telegram HTML, the streaming-safe default.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string $html Telegram HTML text.
     * @param array<string, mixed>|null $keyboard Inline keyboard markup.
     * @param bool $silent Whether the message arrives without a notification.
     * @return \Crustum\AiInteraction\Transport\Contract\SentRef Sent message handle.
     */
    public function sendHtml(Target $target, string $html, ?array $keyboard = null, bool $silent = false): SentRef
    {
        $result = $this->call('sendMessage', [
            ...$this->target($target),
            'text' => $html,
            'parse_mode' => 'HTML',
            'disable_notification' => $silent,
            ...($keyboard === null ? [] : ['reply_markup' => $keyboard]),
        ]);

        return new SentRef((string)($result['message_id'] ?? ''), $result);
    }

    /**
     * Edit a message with Telegram HTML.
     *
     * Editing to identical text is a Telegram error nobody needs to hear
     * about, so failures here are swallowed.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string $messageId Platform message handle.
     * @param string $html Telegram HTML replacement text.
     * @param array<string, mixed>|null $keyboard Inline keyboard markup.
     * @return void
     */
    public function editHtml(Target $target, string $messageId, string $html, ?array $keyboard = null): void
    {
        try {
            $this->call('editMessageText', [
                ...$this->messageTarget($target, $messageId),
                'text' => $html,
                'parse_mode' => 'HTML',
                ...($keyboard === null ? [] : ['reply_markup' => $keyboard]),
            ]);
        } catch (TelegramException) {
            return;
        }
    }

    /**
     * Stop the button spinner on a tapped inline keyboard.
     *
     * @param string $callbackId Callback query id.
     * @param string $text Notice text.
     * @return void
     */
    public function answerCallback(string $callbackId, string $text = ''): void
    {
        try {
            $this->call('answerCallbackQuery', [
                'callback_query_id' => $callbackId,
                ...($text === '' ? [] : ['text' => $text]),
            ]);
        } catch (TelegramException) {
            return;
        }
    }

    /**
     * Add a reaction.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string $messageId Platform message handle.
     * @param string $emoji Reaction emoji.
     * @return void
     */
    public function addReaction(Target $target, string $messageId, string $emoji): void
    {
        $this->call('setMessageReaction', [
            ...$this->messageTarget($target, $messageId),
            'reaction' => [['type' => 'emoji', 'emoji' => $emoji]],
        ]);
    }

    /**
     * Remove a reaction.
     *
     * Telegram clears all reactions at once, so the emoji is accepted for
     * interface conformance and ignored.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string $messageId Platform message handle.
     * @param string $emoji Reaction emoji, ignored.
     * @return void
     */
    public function removeReaction(Target $target, string $messageId, string $emoji = ''): void
    {
        $this->call('setMessageReaction', [
            ...$this->messageTarget($target, $messageId),
            'reaction' => [],
        ]);
    }

    /**
     * Update the thread status.
     *
     * An idle status clears the indicator, so nothing is sent.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string|null $status Thread status, idle clears it.
     * @return void
     */
    public function updateStatus(Target $target, ?string $status = null): void
    {
        if ($status === 'idle') {
            return;
        }

        $this->call('sendChatAction', [...$this->target($target), 'action' => 'typing']);
    }

    /**
     * Chat by id.
     *
     * @param string|int $chatId Chat id.
     * @return array<string, mixed>
     */
    public function getChat(string|int $chatId): array
    {
        return $this->call('getChat', ['chat_id' => (string)$chatId]);
    }

    /**
     * Channel member count, null for private chats.
     *
     * @param string|int $chatId Chat id.
     * @return ?int
     */
    public function getChatMemberCount(string|int $chatId): ?int
    {
        $result = array_values($this->call('getChatMemberCount', ['chat_id' => (string)$chatId]));

        return $result === [] ? null : (int)$result[0];
    }

    /**
     * Find a public chat by username.
     *
     * @param string $username Chat username with or without a leading @.
     * @return array<string, mixed>|null
     */
    public function findChat(string $username): ?array
    {
        try {
            $chat = $this->call('getChat', ['chat_id' => '@' . ltrim($username, '#@')]);
        } catch (TelegramRequestException $telegramRequestException) {
            /** @var array<string, mixed>|null $result */
            $result = json_decode((string)$telegramRequestException->response()->getBody(), true);
            $description = strtolower((string)(is_array($result) ? ($result['description'] ?? '') : ''));

            if (!str_contains($description, 'not found') && !str_contains($description, 'invalid')) {
                throw $telegramRequestException;
            }

            return null;
        }

        return ($chat['id'] ?? null) === null ? null : $chat;
    }

    /**
     * Channel by id.
     *
     * Private chats carry no member count, so it is skipped there.
     *
     * @param string $id Chat id.
     * @return \Crustum\AiInteraction\Transport\Contract\ChannelRef|null Channel reference, null when unknown.
     */
    public function getChannel(string $id): ?ChannelRef
    {
        try {
            $chat = $this->getChat($id);
        } catch (TelegramRequestException) {
            return null;
        }

        if (($chat['id'] ?? null) === null) {
            return null;
        }

        $private = ($chat['type'] ?? null) === 'private';
        $memberCount = $private ? null : $this->getChatMemberCount($id);

        return new ChannelRef(
            id: (string)$chat['id'],
            name: isset($chat['title']) ? (string)$chat['title'] : (isset($chat['username']) ? (string)$chat['username'] : (isset($chat['first_name']) ? (string)$chat['first_name'] : null)),
            isDirectMessage: $private,
            memberCount: $memberCount,
        );
    }

    /**
     * Find a public chat by username.
     *
     * Member count stays lazy (the dialog channel resolves it through
     * `getChannel`), so a lookup costs a single API call.
     *
     * @param string $name Chat username with or without a leading @.
     * @return \Crustum\AiInteraction\Transport\Contract\ChannelRef|null Channel reference, null when unknown.
     */
    public function findChannel(string $name): ?ChannelRef
    {
        $chat = $this->findChat($name);

        if ($chat === null || ($chat['id'] ?? null) === null) {
            return null;
        }

        $id = (string)$chat['id'];
        $private = ($chat['type'] ?? null) === 'private';

        return new ChannelRef(
            id: $id,
            name: isset($chat['title']) ? (string)$chat['title'] : (isset($chat['username']) ? (string)$chat['username'] : (isset($chat['first_name']) ? (string)$chat['first_name'] : ltrim($name, '#@'))),
            isDirectMessage: $private,
        );
    }

    /**
     * File record for the attachment.
     *
     * @param string $fileId Platform file id.
     * @return array<string, mixed>
     */
    public function getFile(string $fileId): array
    {
        return $this->call('getFile', ['file_id' => $fileId]);
    }

    /**
     * File URL for the path.
     *
     * @param string $path File path.
     * @return string
     */
    public function fileUrl(string $path): string
    {
        $encoded = collection(explode('/', $path))->map(fn(string $segment): string => rawurlencode($segment))->implode('/');

        return self::API_BASE . "/file/bot{$this->botToken}/{$encoded}";
    }

    /**
     * Long-poll for updates since the given offset.
     *
     * Telegram holds the connection open until something happens or the
     * timeout expires, which is what makes this cheap to run in a loop and
     * what removes any need for a public URL.
     *
     * @param int $offset Offset of the next update.
     * @param int $timeoutSeconds Long-poll timeout in seconds.
     * @return list<array<string, mixed>>
     */
    public function getUpdates(int $offset, int $timeoutSeconds): array
    {
        $response = $this->call('getUpdates', [
            'offset' => $offset,
            'timeout' => $timeoutSeconds,
            'allowed_updates' => self::UPDATES,
        ], $timeoutSeconds + 10);

        /** @var list<array<string, mixed>> $updates */
        $updates = array_values(array_filter($response, is_array(...)));

        return $updates;
    }

    /**
     * Send the attachment.
     *
     * Remote URLs go straight to Telegram; everything else uploads as
     * multipart, the way the AiDialog driver sends stored files.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param \Crustum\AiInteraction\Transport\Contract\OutboundAttachment $attachment Message attachment.
     * @param string|null $caption Message caption.
     * @return \Crustum\AiInteraction\Transport\Contract\SentRef Sent message handle.
     */
    public function sendAttachment(Target $target, OutboundAttachment $attachment, ?string $caption = null): SentRef
    {
        $field = match (true) {
            str_starts_with($attachment->mimeType, 'image/') => 'photo',
            str_starts_with($attachment->mimeType, 'audio/') => 'audio',
            str_starts_with($attachment->mimeType, 'video/') => 'video',
            default => 'document',
        };

        $params = [
            ...$this->target($target),
            ...($caption === null ? [] : ['caption' => $caption]),
        ];

        if ($this->isRemote($attachment)) {
            $result = $this->call('send' . ucfirst($field), [...$params, $field => (string)$attachment->url]);
        } else {
            $result = $this->callWithFile(
                'send' . ucfirst($field),
                $params,
                $field,
                $attachment->contents ?? ($attachment->path !== null ? (string)file_get_contents($attachment->path) : ''),
                $attachment->name,
            );
        }

        return new SentRef((string)($result['message_id'] ?? ''), $result);
    }

    /**
     * Download the attachment.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\AttachmentRef $file Attachment reference.
     * @param int $maxBytes Maximum response size in bytes.
     * @param int $timeout Request timeout in seconds.
     * @return string
     */
    public function downloadAttachment(AttachmentRef $file, int $maxBytes, int $timeout): string
    {
        $fileId = (string)$file->id;

        try {
            $file = $this->getFile($fileId);
        } catch (TelegramException) {
            throw new TelegramException(__d('crustum/ai_interaction', 'Unable to download the Telegram attachment [{0}].', $fileId));
        }

        $path = (string)($file['file_path'] ?? '');

        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '..') || str_contains($path, '\\')) {
            throw new TelegramException(__d('crustum/ai_interaction', 'Telegram returned an unusable path for the attachment [{0}].', $fileId));
        }

        try {
            $response = $this->http()->get($this->fileUrl($path), [], ['timeout' => $timeout]);
        } catch (Throwable $throwable) {
            throw $this->scrubbed($throwable, __d('crustum/ai_interaction', 'Unable to download the Telegram attachment [{0}].', $fileId));
        }

        if ($response->getStatusCode() >= 400) {
            throw new TelegramException(__d('crustum/ai_interaction', 'Unable to download the Telegram attachment [{0}].', $fileId));
        }

        $body = (string)$response->getBody();

        if (strlen($body) > $maxBytes) {
            throw new TelegramException(__d('crustum/ai_interaction', 'Telegram attachment [{0}] exceeds the {1} byte limit.', $fileId, $maxBytes));
        }

        return $body;
    }

    /**
     * Telegram API call.
     *
     * Single HTTP path with one inline flood-limit retry. Error messages
     * never carry the bot token.
     *
     * @param string $method API method.
     * @param array<string, mixed> $params API parameters.
     * @param int|null $timeout Request timeout in seconds.
     * @return array<string, mixed>
     */
    public function call(string $method, array $params, ?int $timeout = null): array
    {
        $retried = false;

        while (true) {
            try {
                $response = $this->http()->post(self::API_BASE . "/bot{$this->botToken}/{$method}", $params, [
                    'headers' => ['Accept' => 'application/json'],
                    'timeout' => $timeout ?? $this->timeout,
                    'type' => 'json',
                ]);
            } catch (ClientExceptionInterface $exception) {
                throw $this->scrubbed($exception);
            }

            if ($response->getStatusCode() < 400) {
                /** @var array<string, mixed>|null $decoded */
                $decoded = json_decode((string)$response->getBody(), true);
                $result = is_array($decoded) ? $decoded['result'] ?? null : null;

                if ($result === null) {
                    return [];
                }

                return is_array($result) ? $result : [$result];
            }

            $exception = $this->requestFailed($method, $response);

            if ($retried || !$exception instanceof TelegramRateLimitedException || !$this->waitsOutRateLimit($exception)) {
                throw $exception;
            }

            $retried = true;

            sleep($exception->retryAfter());
        }
    }

    /**
     * Bot identity.
     *
     * @return array<string, mixed> Bot user record.
     */
    public function getMe(): array
    {
        return $this->call('getMe', []);
    }

    /**
     * Current webhook state.
     *
     * @return array<string, mixed> Webhook info record.
     */
    public function getWebhookInfo(): array
    {
        return $this->call('getWebhookInfo', []);
    }

    /**
     * Remove the webhook.
     *
     * @return bool Whether the webhook was removed.
     */
    public function deleteWebhook(): bool
    {
        $this->call('deleteWebhook', ['drop_pending_updates' => true]);

        return true;
    }

    /**
     * API call with a file upload.
     *
     * @param string $method API method.
     * @param array<string, mixed> $params API parameters.
     * @param string $field File field.
     * @param string $contents File bytes.
     * @param string $filename File name.
     * @param int|null $timeout Request timeout in seconds.
     * @return array<string, mixed>
     */
    public function callWithFile(string $method, array $params, string $field, string $contents, string $filename, ?int $timeout = null): array
    {
        $retried = false;

        while (true) {
            $form = new FormData();

            foreach ($params as $key => $value) {
                $form->add((string)$key, (string)$value);
            }

            $stream = fopen('php://temp', 'r+');

            if (!is_resource($stream)) {
                throw new TelegramException(__d('crustum/ai_interaction', 'Unable to prepare the Telegram attachment upload.'));
            }

            fwrite($stream, $contents);
            rewind($stream);
            $form->addFile($field, $stream)->filename($filename);
            fclose($stream);

            try {
                $response = $this->http()->post(self::API_BASE . "/bot{$this->botToken}/{$method}", (string)$form, [
                    'headers' => ['Content-Type' => $form->contentType()],
                    'timeout' => $timeout ?? $this->timeout,
                ]);
            } catch (ClientExceptionInterface $exception) {
                throw $this->scrubbed($exception);
            }

            if ($response->getStatusCode() < 400) {
                /** @var array<string, mixed>|null $decoded */
                $decoded = json_decode((string)$response->getBody(), true);
                $result = is_array($decoded) ? $decoded['result'] ?? null : null;

                if ($result === null) {
                    return [];
                }

                return is_array($result) ? $result : [$result];
            }

            $exception = $this->requestFailed($method, $response);

            if ($retried || !$exception instanceof TelegramRateLimitedException || !$this->waitsOutRateLimit($exception)) {
                throw $exception;
            }

            $retried = true;

            sleep($exception->retryAfter());
        }
    }

    /**
     * Send a card.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param \Crustum\AiInteraction\Card\Card $card Message card.
     * @return \Crustum\AiInteraction\Transport\Contract\SentRef Sent message handle.
     */
    protected function sendCard(Target $target, Card $card): SentRef
    {
        if (!array_key_exists('telegram', $card->raw())) {
            try {
                $result = $this->call('sendRichMessage', [...new RichMessage()->render($card), ...$this->target($target)]);

                return new SentRef((string)($result['message_id'] ?? ''), $result);
            } catch (TelegramRequestException $requestException) {
                if (!$this->unsupportedRichMessage($requestException)) {
                    throw $requestException;
                }
            }
        }

        $render = new Keyboard()->render($card);
        unset($render['chat_id'], $render['message_thread_id'], $render['message_id']);

        $result = $this->apiWithMarkdown('sendMessage', [...$render, ...$this->target($target)]);

        return new SentRef((string)($result['message_id'] ?? ''), $result);
    }

    /**
     * Edit a message with a card.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string $messageId Platform message handle.
     * @param \Crustum\AiInteraction\Card\Card $card Message card.
     * @return void
     */
    protected function editCard(Target $target, string $messageId, Card $card): void
    {
        $params = $this->messageTarget($target, $messageId);

        if (!array_key_exists('telegram', $card->raw())) {
            try {
                $this->call('editMessageText', [...new RichMessage()->render($card), ...$params]);

                return;
            } catch (TelegramRequestException $requestException) {
                if (!$this->unsupportedRichMessage($requestException)) {
                    throw $requestException;
                }
            }
        }

        $render = new Keyboard()->render($card);
        unset($render['chat_id'], $render['message_thread_id'], $render['message_id']);

        $this->apiWithMarkdown('editMessageText', [...$render, ...$params]);
    }

    /**
     * Whether the failure is an unsupported rich message.
     *
     * @param \Crustum\AiInteraction\Transport\Telegram\TelegramRequestException $requestException Failed request exception.
     * @return bool
     */
    protected function unsupportedRichMessage(TelegramRequestException $requestException): bool
    {
        /** @var array<string, mixed>|null $result */
        $result = json_decode((string)$requestException->response()->getBody(), true);
        $description = strtolower((string)(is_array($result) ? ($result['description'] ?? '') : ''));

        return collection(['method not found', 'unsupported', 'rich_message', 'parse entities', "can't find end"])
            ->filter(fn(string $needle): bool => str_contains($description, $needle))
            ->count() > 0;
    }

    /**
     * Message target parameters.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @return array<string, mixed>
     */
    protected function target(Target $target): array
    {
        return array_filter([
            'chat_id' => $target->channelId,
            'message_thread_id' => $target->threadId === null ? null : (int)$target->threadId,
        ], fn(mixed $value): bool => $value !== null);
    }

    /**
     * Message edit parameters.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string $messageId Platform message handle.
     * @return array<string, mixed>
     */
    protected function messageTarget(Target $target, string $messageId): array
    {
        return [
            'chat_id' => $target->channelId,
            'message_id' => $this->messageTargetId($messageId),
        ];
    }

    /**
     * Message target id.
     *
     * Inbound ids arrive as `channel:message`; plain ids pass through.
     *
     * @param string $messageId Platform message handle.
     * @return int
     */
    protected function messageTargetId(string $messageId): int
    {
        $position = strrpos($messageId, ':');

        return (int)($position === false ? $messageId : substr($messageId, $position + 1));
    }

    /**
     * Whether the attachment is remote.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\OutboundAttachment $attachment Message attachment.
     * @return bool
     */
    protected function isRemote(OutboundAttachment $attachment): bool
    {
        $url = (string)$attachment->url;

        return $attachment->contents === null
            && $attachment->path === null
            && (str_starts_with($url, 'http://') || str_starts_with($url, 'https://'));
    }

    /**
     * API call with a MarkdownV2 fallback to plain text.
     *
     * @param string $method API method.
     * @param array<string, mixed> $params API parameters.
     * @param string|null $plainText Plain text fallback.
     * @return array<string, mixed>
     */
    protected function apiWithMarkdown(string $method, array $params, ?string $plainText = null): array
    {
        try {
            return $this->call($method, $params);
        } catch (TelegramRequestException $telegramRequestException) {
            /** @var array<string, mixed>|null $result */
            $result = json_decode((string)$telegramRequestException->response()->getBody(), true);
            $description = strtolower((string)(is_array($result) ? ($result['description'] ?? '') : ''));

            if (!array_key_exists('parse_mode', $params)) {
                throw $telegramRequestException;
            }

            $parseMode = $params['parse_mode'];

            if (!is_string($parseMode) || (!str_contains($description, 'parse entities') && !str_contains($description, "can't find end"))) {
                throw $telegramRequestException;
            }

            if ($parseMode === 'HTML') {
                $params['text'] = html_entity_decode(strip_tags((string)($params['text'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            } elseif ($plainText !== null) {
                $params['text'] = $plainText;
            }

            unset($params['parse_mode']);

            return $this->call($method, $params);
        }
    }

    /**
     * Rejected request exception.
     *
     * @param string $method API method.
     * @param \Psr\Http\Message\ResponseInterface $response Platform response.
     * @return \Crustum\AiInteraction\Transport\Telegram\TelegramRequestException
     */
    protected function requestFailed(string $method, ResponseInterface $response): TelegramRequestException
    {
        /** @var array<string, mixed>|null $result */
        $result = json_decode((string)$response->getBody(), true);
        $description = (string)(is_array($result) ? ($result['description'] ?? __d('crustum/ai_interaction', 'unknown error')) : __d('crustum/ai_interaction', 'unknown error'));

        $message = $this->scrub(__d(
            'crustum/ai_interaction',
            'Telegram API call [{0}] failed with status [{1}] and error [{2}].',
            $method,
            $response->getStatusCode(),
            $description,
        ));

        if (is_array($result) && (int)($result['error_code'] ?? 0) === 409) {
            return new TelegramConflictException(
                __d('crustum/ai_interaction', 'Another process is already polling this bot. Telegram delivers each message to only one poller, so stop the other session before starting this one.'),
                $response,
            );
        }

        $delay = $this->rateLimitDelay($response);

        return $delay === null
            ? new TelegramRequestException($message, $response)
            : new TelegramRateLimitedException($message, $response, $delay);
    }

    /**
     * Retry delay for the platform response.
     *
     * @param \Psr\Http\Message\ResponseInterface $response Platform response.
     * @return ?int
     */
    protected function rateLimitDelay(ResponseInterface $response): ?int
    {
        /** @var array<string, mixed>|null $result */
        $result = json_decode((string)$response->getBody(), true);

        if ($response->getStatusCode() !== 429 && (!is_array($result) || (int)($result['error_code'] ?? 0) !== 429)) {
            return null;
        }

        $parameters = is_array($result) && is_array($result['parameters'] ?? null) ? $result['parameters'] : [];
        $retryAfter = $parameters['retry_after'] ?? null;

        return is_numeric($retryAfter) ? max(0, (int)$retryAfter) : self::RATE_LIMIT_FALLBACK;
    }

    /**
     * Whether the rate limit waits out inline.
     *
     * @param \Crustum\AiInteraction\Transport\Telegram\TelegramRateLimitedException $exception Rate limit exception.
     * @return bool
     */
    protected function waitsOutRateLimit(TelegramRateLimitedException $exception): bool
    {
        return $exception->retryAfter() <= $this->rateLimitWaitMax;
    }

    /**
     * Platform HTTP client.
     *
     * @return \Cake\Http\Client
     */
    protected function http(): Client
    {
        $this->http ??= new Client(['timeout' => $this->timeout]);

        return $this->http;
    }

    /**
     * Scrubbed exception.
     *
     * @param \Throwable $throwable Platform exception.
     * @param string|null $message Replacement message.
     * @return \Throwable
     */
    protected function scrubbed(Throwable $throwable, ?string $message = null): Throwable
    {
        $text = $this->scrub($message ?? $throwable->getMessage());

        if ($message === null && $text === $throwable->getMessage()) {
            return $throwable;
        }

        return new TelegramException($text);
    }

    /**
     * Scrub the token from the message.
     *
     * @param string $message Exception message.
     * @return string
     */
    protected function scrub(string $message): string
    {
        return $this->botToken === '' ? $message : str_replace($this->botToken, '[redacted]', $message);
    }
}
