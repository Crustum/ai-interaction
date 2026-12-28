<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Slack;

use Cake\Event\EventManager;
use Cake\Http\Client;
use Cake\Http\Client\FormData;
use Cake\Log\Log;
use Cake\Utility\Hash;
use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Card\InvalidCardException;
use Crustum\AiInteraction\Transport\Contract\AttachmentRef;
use Crustum\AiInteraction\Transport\Contract\ChannelRef;
use Crustum\AiInteraction\Transport\Contract\InboundEnvelope;
use Crustum\AiInteraction\Transport\Contract\OutboundAttachment;
use Crustum\AiInteraction\Transport\Contract\OutboundMessage;
use Crustum\AiInteraction\Transport\Contract\RateLimit;
use Crustum\AiInteraction\Transport\Contract\SentRef;
use Crustum\AiInteraction\Transport\Contract\SupportsAttachments;
use Crustum\AiInteraction\Transport\Contract\SupportsChannels;
use Crustum\AiInteraction\Transport\Contract\SupportsDirectMessages;
use Crustum\AiInteraction\Transport\Contract\SupportsHistory;
use Crustum\AiInteraction\Transport\Contract\SupportsReactions;
use Crustum\AiInteraction\Transport\Contract\SupportsStatuses;
use Crustum\AiInteraction\Transport\Contract\SupportsUsers;
use Crustum\AiInteraction\Transport\Contract\Target;
use Crustum\AiInteraction\Transport\Contract\TransportInterface;
use Crustum\AiInteraction\Transport\Contract\UserRef;
use Crustum\AiInteraction\Transport\Slack\Format\BlockKit;
use Generator;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Slack Web API client.
 *
 * One HTTP path for sending, editing, history, lookups, reactions, and
 * attachments, with a single error map: short rate limits are slept
 * through, longer ones surface as {@see \Crustum\AiInteraction\Transport\Slack\SlackRateLimitedException},
 * and an oversized card surfaces as the shared card exception. Socket
 * Mode reuses this client for its Web API calls and opens its connection
 * through {@see \Crustum\AiInteraction\Transport\Slack\SlackClient::socketUrl()}.
 */
class SlackClient implements TransportInterface, SupportsAttachments, SupportsChannels, SupportsDirectMessages, SupportsHistory, SupportsReactions, SupportsStatuses, SupportsUsers
{
    /**
     * Ignored history subtypes.
     *
     * @var array<int, string>
     */
    protected const array IGNORED_HISTORY_SUBTYPES = [
        'message_replied',
        'tombstone',
        'channel_join',
        'channel_leave',
        'channel_topic',
        'channel_purpose',
        'channel_name',
        'channel_archive',
        'channel_unarchive',
        'group_join',
        'group_leave',
        'group_topic',
        'group_purpose',
        'group_name',
        'group_archive',
        'group_unarchive',
    ];

    /**
     * File hosts.
     *
     * Shared with the dialog driver, which allow-lists the same hosts
     * before downloading an attachment.
     *
     * @var array<int, string>
     */
    public const array FILE_HOSTS = ['files.slack.com', 'enterprise.slack.com', '*.enterprise.slack.com'];

    /**
     * Upload hosts.
     *
     * @var array<int, string>
     */
    protected const array UPLOAD_HOSTS = ['files.slack.com', '*.slack.com'];

    /**
     * Ignored file modes.
     *
     * @var array<int, string>
     */
    protected const array IGNORED_FILE_MODES = ['tombstone', 'hidden_by_limit'];

    /**
     * History page size.
     *
     * @var int
     */
    protected const int PER_PAGE = 200;

    /**
     * History message ceiling.
     *
     * @var int
     */
    public const int MAX_MESSAGES = 500;

    /**
     * Thinking status text.
     *
     * @var string
     */
    public const string THINKING = 'is thinking...';

    /**
     * Emoji shortcodes, keyed by unicode character.
     *
     * First shortcode per emoji, mirroring the platform shortcode list.
     *
     * @var array<string, string>
     */
    protected const array SHORTCODES = [
        '👍' => 'thumbsup',
        '👎' => 'thumbsdown',
        '❤' => 'heart',
        '😊' => 'blush',
        '😂' => 'joy',
        '🤔' => 'thinking_face',
        '👀' => 'eyes',
        '🔥' => 'fire',
        '✅' => 'white_check_mark',
        '❌' => 'x',
        '❓' => 'question',
        '🎉' => 'tada',
        '🚀' => 'rocket',
        '⭐' => 'star',
        '👋' => 'wave',
        '👏' => 'clap',
        '💯' => '100',
        '⚠' => 'warning',
        '🙌' => 'raised_hands',
        '💪' => 'muscle',
        '👌' => 'ok_hand',
        '😢' => 'cry',
        '📝' => 'memo',
        '⚙' => 'gear',
        '🔧' => 'wrench',
        '🐛' => 'bug',
        '📅' => 'date',
        '🕐' => 'clock1',
        '☀' => 'sunny',
        '🌈' => 'rainbow',
    ];

    /**
     * Bot id.
     */
    protected string $botId = '';

    /**
     * Bot user id.
     */
    protected string $botUserId = '';

    /**
     * App id.
     */
    protected string $appId = '';

    /**
     * Whether the bot identity is resolved.
     */
    protected bool $botIdentityResolved = false;

    /**
     * @param string $botToken Bot token (xoxb-…) for the Web API.
     * @param \Cake\Http\Client|null $http HTTP client, created when omitted.
     * @param int $maxInlineWait Maximum rate limit delay in seconds slept through inline.
     * @param string|null $appToken App-level token (xapp-…) with connections:write for Socket Mode.
     */
    public function __construct(
        protected string $botToken,
        protected ?Client $http = null,
        protected int $maxInlineWait = RateLimit::INLINE_MAX,
        protected ?string $appToken = null,
    ) {
        if (trim($this->botToken) === '') {
            throw new SlackException(__d('crustum/ai_interaction', 'No Slack bot token. Install the app to the workspace and set the bot token.'));
        }

        $this->http ??= new Client(['timeout' => 30]);
        $this->http->setEventManager(EventManager::instance());
    }

    /**
     * Seed a known bot identity.
     *
     * Hosts that resolve the identity themselves (the owning driver already
     * called `auth.test`) pass it in so history reads do not pay for a
     * second lookup.
     *
     * @param string $botUserId Bot user id.
     * @param string $botId Bot id.
     * @param string $appId App id.
     * @return void
     */
    public function seedIdentity(string $botUserId, string $botId, string $appId): void
    {
        $this->botUserId = $botUserId;
        $this->botId = $botId;
        $this->appId = $appId;
        $this->botIdentityResolved = $botUserId !== '' || $botId !== '' || $appId !== '';
    }

    /**
     * Raw Web API call.
     *
     * Escape hatch for host setup flows (app manifests, bot lookups) that
     * live outside the transport surface.
     *
     * @param string $method API method name.
     * @param array<string, mixed> $params API parameters.
     * @param bool $asForm Whether to send as form.
     * @return array<string, mixed> Decoded response.
     */
    public function call(string $method, array $params, bool $asForm = false): array
    {
        return $this->api($method, $params, $asForm);
    }

    /**
     * Send a message to a target.
     *
     * An ephemeral recipient routes through chat.postEphemeral; anything
     * else posts into the thread.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param \Crustum\AiInteraction\Transport\Contract\OutboundMessage $message Outbound message.
     * @param array<string, mixed> $options Extra payload fields (for example `unfurl_links`).
     * @return \Crustum\AiInteraction\Transport\Contract\SentRef Sent message handle.
     */
    public function send(Target $target, OutboundMessage $message, array $options = []): SentRef
    {
        if ($message->ephemeralUser instanceof UserRef && !$target->directMessage) {
            return $this->postEphemeral($target, $message->ephemeralUser, $message);
        }

        if ($message->card instanceof Card) {
            $payload = new BlockKit()->render($message->card);
            unset($payload['channel'], $payload['thread_ts'], $payload['user'], $payload['ts']);
            $payload = array_replace($payload, ['channel' => $target->channelId]);
        } else {
            $payload = ['channel' => $target->channelId, 'text' => BlockKit::escape($message->text ?? '')];
        }

        if ($target->threadId !== null) {
            $payload['thread_ts'] = $target->threadId;
        }

        $result = $this->api('chat.postMessage', array_replace($payload, $options));

        return new SentRef((string)($result['ts'] ?? ''), $result);
    }

    /**
     * Send markdown as a first-class Slack message.
     *
     * Plain strings post as escaped text; markdown posts as markdown_text
     * so bare addresses do not grow mailto links.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string $markdown Markdown source.
     * @param string|null $threadTs Thread timestamp, if any.
     * @return \Crustum\AiInteraction\Transport\Contract\SentRef Sent message handle.
     */
    public function postMarkdown(Target $target, string $markdown, ?string $threadTs = null): SentRef
    {
        $result = $this->api('chat.postMessage', array_filter([
            'channel' => $target->channelId,
            'markdown_text' => BlockKit::markdown($markdown),
            'thread_ts' => $threadTs ?? $target->threadId,
        ], fn(mixed $value): bool => $value !== null));

        return new SentRef((string)($result['ts'] ?? ''), $result);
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
            $payload = new BlockKit()->render($message->card);
            unset($payload['channel'], $payload['thread_ts'], $payload['user'], $payload['ts']);
            $payload = array_replace($payload, ['channel' => $target->channelId, 'ts' => $messageId]);
        } else {
            $payload = [
                'channel' => $target->channelId,
                'ts' => $messageId,
                'text' => BlockKit::escape($message->text ?? ''),
            ];
        }

        $this->api('chat.update', $payload);
    }

    /**
     * Edit a previously sent message into markdown.
     *
     * Markdown edits replace the blocks outright, the way the composer does.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string $messageId Platform message handle.
     * @param string $markdown Replacement markdown source.
     * @return void
     */
    public function editMarkdown(Target $target, string $messageId, string $markdown): void
    {
        $this->api('chat.update', [
            'channel' => $target->channelId,
            'ts' => $messageId,
            'text' => BlockKit::escape($markdown),
            'blocks' => [['type' => 'markdown', 'text' => BlockKit::markdown($markdown)]],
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
        $this->api('chat.delete', [
            'channel' => $target->channelId,
            'ts' => $messageId,
        ]);
    }

    /**
     * Show a note only one person sees.
     *
     * Threads that already have replies carry the thread; a fresh thread
     * posts at the channel level, and a direct message posts as a regular
     * message since everything there is already private.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param \Crustum\AiInteraction\Transport\Contract\UserRef $to Message recipient.
     * @param \Crustum\AiInteraction\Transport\Contract\OutboundMessage|string $content Note content.
     * @return \Crustum\AiInteraction\Transport\Contract\SentRef Sent message handle.
     */
    public function postEphemeral(Target $target, UserRef $to, OutboundMessage|string $content): SentRef
    {
        if ($target->directMessage) {
            return $this->send(new Target($target->channelId, $target->threadId, false), $content instanceof OutboundMessage ? $content : OutboundMessage::text($content));
        }

        if ($content instanceof OutboundMessage && $content->card instanceof Card) {
            $payload = new BlockKit()->render($content->card);
            unset($payload['channel'], $payload['thread_ts'], $payload['user'], $payload['ts']);
            $payload = array_replace($payload, ['channel' => $target->channelId]);
        } else {
            $text = $content instanceof OutboundMessage ? $content->text ?? '' : $content;
            $payload = ['channel' => $target->channelId, 'text' => BlockKit::escape($text)];
        }

        $payload['user'] = $to->id;

        if ($target->threadId !== null && $this->hasReplies($target->channelId, $target->threadId)) {
            $payload['thread_ts'] = $target->threadId;
        }

        $result = $this->api('chat.postEphemeral', $payload);

        return new SentRef((string)($result['message_ts'] ?? ''), $result);
    }

    /**
     * Open a direct message.
     *
     * @param string $userId Recipient id.
     * @return string Direct message channel id.
     */
    public function openDirectMessage(string $userId): string
    {
        $result = $this->api('conversations.open', ['users' => $userId]);
        $channel = (string)Hash::get($result, 'channel.id', '');

        if ($channel === '') {
            throw new SlackException(__d('crustum/ai_interaction', 'Unable to resolve a Slack direct message channel.'));
        }

        return $channel;
    }

    /**
     * Update the thread status.
     *
     * Threads without an id carry no status UI, so there is nothing to set.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Status target.
     * @param string|null $status Status text; the thinking default when omitted.
     * @param bool $announce Whether the status also shows as a loading message.
     * @return void
     */
    public function updateStatus(Target $target, ?string $status = null, bool $announce = false): void
    {
        $threadTs = $target->threadId;

        if ($threadTs === null) {
            return;
        }

        $this->api('assistant.threads.setStatus', [
            'channel_id' => $target->channelId,
            'thread_ts' => $threadTs,
            'status' => $status ?? __d('crustum/ai_interaction', 'is thinking...'),
            ...$announce ? ['loading_messages' => [$status ?? __d('crustum/ai_interaction', 'is thinking...')]] : [],
        ]);
    }

    /**
     * Add a reaction.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string $messageId Message timestamp.
     * @param string $emoji Reaction emoji, unicode or shortcode.
     * @return void
     */
    public function addReaction(Target $target, string $messageId, string $emoji): void
    {
        $this->react('reactions.add', $target->channelId, $messageId, $emoji);
    }

    /**
     * Remove a reaction.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string $messageId Message timestamp.
     * @param string $emoji Reaction emoji, unicode or shortcode.
     * @return void
     */
    public function removeReaction(Target $target, string $messageId, string $emoji): void
    {
        $this->react('reactions.remove', $target->channelId, $messageId, $emoji);
    }

    /**
     * React to a message.
     *
     * @param string $method API method.
     * @param string $channelId Channel id.
     * @param string $messageId Message timestamp.
     * @param string $emoji Reaction emoji, unicode or shortcode.
     * @return void
     */
    protected function react(string $method, string $channelId, string $messageId, string $emoji): void
    {
        $this->api($method, [
            'channel' => $channelId,
            'timestamp' => $messageId,
            'name' => self::shortcode($emoji),
        ]);
    }

    /**
     * Render an emoji as a Slack shortcode.
     *
     * @param string $emoji Raw emoji input, unicode or shortcode.
     * @return string Slack shortcode without colons.
     */
    public static function shortcode(string $emoji): string
    {
        $cleaned = trim(trim($emoji), ':');

        return self::SHORTCODES[$cleaned] ?? $cleaned;
    }

    /**
     * List channel or thread history, newest first.
     *
     * Thread reads collect up to the limit and reverse the tail; channel
     * reads stream pages lazily in the order Slack hands them over, so a
     * reader that stops early stops the pagination too.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Channel history target.
     * @param int|null $limit Message limit.
     * @param string|null $cursor Pagination cursor (oldest timestamp for channel reads).
     * @return iterable<int, \Crustum\AiInteraction\Transport\Contract\InboundEnvelope> History envelopes.
     */
    public function listMessages(Target $target, ?int $limit = null, ?string $cursor = null): iterable
    {
        $channelId = $target->channelId;
        $threadTs = $target->threadId;
        $limit = $limit === null ? self::MAX_MESSAGES : max(1, min($limit, self::MAX_MESSAGES));
        $target = new Target($channelId, $threadTs);

        if ($threadTs === null) {
            yield from $this->historyPages($target, $cursor, $limit);

            return;
        }

        yield from $this->reversedTail($this->historyPages($target, $cursor, self::MAX_MESSAGES), $limit);
    }

    /**
     * Thread history pages.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target History target.
     * @param string|null $latest Latest timestamp.
     * @param int $limit Message limit.
     * @return \Generator<int, \Crustum\AiInteraction\Transport\Contract\InboundEnvelope>
     */
    protected function historyPages(Target $target, ?string $latest, int $limit): Generator
    {
        $messages = $this->paginate($target->threadId !== null ? 'conversations.replies' : 'conversations.history', [
            'channel' => $target->channelId,
            'ts' => $target->threadId,
            'latest' => $latest,
        ], 'messages', $limit);

        foreach ($messages as $message) {
            if (in_array($message['subtype'] ?? null, self::IGNORED_HISTORY_SUBTYPES, true)) {
                continue;
            }

            yield $this->historyEnvelope($message, $target);
        }
    }

    /**
     * Normalize one history message.
     *
     * History keeps the raw text the driver kept: unlike live events, past
     * messages are not re-parsed for the agent.
     *
     * @param array<string, mixed> $message Slack message.
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target History target.
     * @return \Crustum\AiInteraction\Transport\Contract\InboundEnvelope History envelope.
     */
    protected function historyEnvelope(array $message, Target $target): InboundEnvelope
    {
        $ts = (string)($message['ts'] ?? '');
        $userId = (string)($message['user'] ?? $message['bot_id'] ?? '');
        $botId = (string)($message['bot_id'] ?? '');

        return new InboundEnvelope(
            $target,
            new UserRef(
                $userId,
                isBot: $botId !== '',
                isSelf: $this->isSelf($userId, $botId, (string)(Hash::get($message, 'bot_profile.app_id') ?? ''), ''),
            ),
            (string)($message['text'] ?? ''),
            (string)($message['text'] ?? ''),
            eventId: $ts !== '' ? $ts : null,
            sentAt: $ts !== '' ? (float)$ts : null,
            editedAt: ($edited = (string)Hash::get($message, 'edited.ts', '')) !== '' ? (float)$edited : null,
            rawPayload: $message,
        );
    }

    /**
     * Paginated API results.
     *
     * @param string $method API method.
     * @param array<string, mixed> $parameters API parameters.
     * @param string $key Result key.
     * @param int $limit Result limit.
     * @return \Generator<int, array<string, mixed>>
     */
    protected function paginate(string $method, array $parameters, string $key, int $limit = PHP_INT_MAX): Generator
    {
        $cursor = null;
        $seen = [];

        do {
            $result = $this->api($method, array_filter([
                ...$parameters,
                'limit' => min($limit, self::PER_PAGE),
                'cursor' => $cursor,
            ], fn(mixed $value): bool => $value !== null), asForm: true);

            foreach ((array)($result[$key] ?? []) as $item) {
                if (is_array($item)) {
                    yield $item;

                    if (--$limit === 0) {
                        return;
                    }
                }
            }

            $seen[$cursor ?? ''] = true;
            $cursor = (string)Hash::get($result, 'response_metadata.next_cursor', '');
        } while ($cursor !== '' && !isset($seen[$cursor]));
    }

    /**
     * Reversed message tail.
     *
     * @param \Generator<int, \Crustum\AiInteraction\Transport\Contract\InboundEnvelope> $messages Thread messages.
     * @param int $limit Message limit.
     * @return \Generator<int, \Crustum\AiInteraction\Transport\Contract\InboundEnvelope>
     */
    protected function reversedTail(Generator $messages, int $limit): Generator
    {
        $tail = [];

        foreach ($messages as $message) {
            $tail[] = $message;

            if (count($tail) > $limit) {
                array_shift($tail);
            }
        }

        yield from array_reverse($tail);
    }

    /**
     * Whether the thread already has replies.
     *
     * @param string $channelId Channel id.
     * @param string $threadTs Thread timestamp.
     * @return bool
     */
    protected function hasReplies(string $channelId, string $threadTs): bool
    {
        $result = $this->api('conversations.replies', [
            'channel' => $channelId,
            'ts' => $threadTs,
            'limit' => 2,
        ], asForm: true);

        $messages = (array)($result['messages'] ?? []);
        $latest = $messages === [] ? [] : (array)end($messages);

        return ($latest['ts'] ?? $threadTs) !== $threadTs;
    }

    /**
     * Channel by id.
     *
     * @param string $id Channel id.
     * @return \Crustum\AiInteraction\Transport\Contract\ChannelRef Channel reference.
     */
    public function getChannel(string $id): ChannelRef
    {
        $result = $this->api('conversations.info', [
            'channel' => $id,
            'include_num_members' => true,
        ], asForm: true);
        $found = (array)($result['channel'] ?? []);

        return new ChannelRef(
            id: (string)($found['id'] ?? $id),
            name: isset($found['name']) ? (string)$found['name'] : null,
            isDirectMessage: (bool)($found['is_im'] ?? false),
            memberCount: isset($found['num_members']) ? (int)$found['num_members'] : null,
        );
    }

    /**
     * Find a channel by name.
     *
     * Falls back to public channels when the private channel scope is
     * missing from the token.
     *
     * @param string $name Channel name.
     * @return \Crustum\AiInteraction\Transport\Contract\ChannelRef|null Channel reference, null when unknown.
     */
    public function findChannel(string $name): ?ChannelRef
    {
        $name = ltrim($name, '#@');

        try {
            return $this->channelNamed($name, 'public_channel,private_channel');
        } catch (SlackException $slackException) {
            if (!str_contains($slackException->getMessage(), 'missing_scope')) {
                throw $slackException;
            }

            return $this->channelNamed($name, 'public_channel');
        }
    }

    /**
     * Named channel.
     *
     * @param string $name Channel name.
     * @param string $types Channel types.
     * @return \Crustum\AiInteraction\Transport\Contract\ChannelRef|null Channel reference, null when unknown.
     */
    protected function channelNamed(string $name, string $types): ?ChannelRef
    {
        foreach ($this->paginate('conversations.list', ['exclude_archived' => true, 'types' => $types], 'channels') as $channel) {
            if (($channel['name'] ?? null) === $name && ($channel['id'] ?? '') !== '') {
                return new ChannelRef(
                    id: (string)$channel['id'],
                    name: $name,
                );
            }
        }

        return null;
    }

    /**
     * User by id.
     *
     * @param string $id User id.
     * @return \Crustum\AiInteraction\Transport\Contract\UserRef|null User reference, null when unknown.
     */
    public function getUser(string $id): ?UserRef
    {
        try {
            $result = $this->api('users.info', ['user' => $id], asForm: true);
        } catch (SlackException) {
            return null;
        }

        /** @var array<string, mixed> $user */
        $user = (array)($result['user'] ?? []);

        return $user === [] ? null : $this->member($user + ['id' => $user['id'] ?? $id]);
    }

    /**
     * Find a user by name.
     *
     * An exact handle wins outright; a lone display-name match resolves,
     * while several display-name matches resolve to nobody.
     *
     * @param string $username Username.
     * @return \Crustum\AiInteraction\Transport\Contract\UserRef|null User reference, null when unknown.
     */
    public function findUser(string $username): ?UserRef
    {
        $username = ltrim($username, '@');
        $displayNamed = [];

        foreach ($this->paginate('users.list', [], 'members') as $member) {
            if (($member['id'] ?? '') === '' || ($member['deleted'] ?? false) === true) {
                continue;
            }

            if (($member['name'] ?? null) === $username) {
                return $this->member($member);
            }

            if (Hash::get($member, 'profile.display_name') === $username) {
                $displayNamed[] = $member;
            }
        }

        return count($displayNamed) === 1 ? $this->member($displayNamed[0]) : null;
    }

    /**
     * Member user.
     *
     * @param array<string, mixed> $member Workspace member.
     * @return \Crustum\AiInteraction\Transport\Contract\UserRef User reference.
     */
    protected function member(array $member): UserRef
    {
        return new UserRef(
            (string)$member['id'],
            (string)($member['name'] ?? ''),
            (string)(Hash::get($member, 'profile.display_name') ?: ($member['real_name'] ?? '')) ?: null,
            (bool)($member['is_bot'] ?? false),
        );
    }

    /**
     * Mention a user.
     *
     * @param string $userId Mentioned user id.
     * @return string Mention markup.
     */
    public function mention(string $userId): string
    {
        return '<@' . $userId . '>';
    }

    /**
     * Who the bot token belongs to.
     *
     * A cheap way to prove the token works, and the identity source
     * history reads resolve against.
     *
     * @return array<string, mixed> The auth.test response.
     */
    public function identity(): array
    {
        return $this->api('auth.test', []);
    }

    /**
     * Socket Mode connection URL.
     *
     * @return string WebSocket URL, empty when Slack returns none.
     */
    public function socketUrl(): string
    {
        if (($this->appToken ?? '') === '') {
            throw new SlackException(__d('crustum/ai_interaction', 'No Slack app-level token. Create one with connections:write for Socket Mode.'));
        }

        return (string)($this->api('apps.connections.open', [], token: $this->appToken)['url'] ?? '');
    }

    /**
     * Download an attachment.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\AttachmentRef $file Attachment reference.
     * @param int $maxBytes Maximum response size in bytes.
     * @param int $timeout Request timeout in seconds.
     * @return string File bytes.
     */
    public function downloadAttachment(AttachmentRef $file, int $maxBytes, int $timeout): string
    {
        $url = (string)$file->url;

        if (!$this->trusted($url, self::FILE_HOSTS)) {
            throw new SlackAttachmentException(__d('crustum/ai_interaction', 'Refusing to download a Slack attachment from an untrusted host.'));
        }

        try {
            $response = $this->http->get($url, [], [
                'headers' => ['Authorization' => 'Bearer ' . $this->botToken],
                'timeout' => $timeout,
            ]);
        } catch (ClientExceptionInterface $clientException) {
            throw new SlackAttachmentException(__d('crustum/ai_interaction', 'Slack attachment download failed: {0}', $clientException->getMessage()), $clientException->getCode(), previous: $clientException);
        }

        if ($response->getStatusCode() !== 200) {
            throw new SlackAttachmentException(__d('crustum/ai_interaction', 'Slack attachment download failed with status [{0}].', $response->getStatusCode()));
        }

        if (str_contains(strtolower($response->getHeaderLine('Content-Type')), 'text/html')) {
            throw new SlackAttachmentException(__d('crustum/ai_interaction', 'Slack returned a sign-in page instead of file bytes. Add the [files:read] scope and reinstall the app.'));
        }

        $declared = (int)$response->getHeaderLine('Content-Length');

        if ($declared > $maxBytes) {
            throw new SlackAttachmentTooLargeException(__d('crustum/ai_interaction', 'Slack attachment exceeds the configured maximum size.'));
        }

        $body = (string)$response->getBody();

        if (strlen($body) > $maxBytes) {
            throw new SlackAttachmentTooLargeException(__d('crustum/ai_interaction', 'Slack attachment exceeds the configured maximum size.'));
        }

        return $body;
    }

    /**
     * Send an attachment through the external upload flow.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param \Crustum\AiInteraction\Transport\Contract\OutboundAttachment $file Outbound attachment.
     * @param string|null $caption Message caption.
     * @return \Crustum\AiInteraction\Transport\Contract\SentRef Sent message handle.
     */
    public function sendAttachment(Target $target, OutboundAttachment $file, ?string $caption = null): SentRef
    {
        $channelId = $target->channelId;
        $threadTs = $target->threadId;
        $contents = $file->contents ?? ($file->path !== null && is_file($file->path) ? (string)file_get_contents($file->path) : '');

        $upload = $this->api('files.getUploadURLExternal', [
            'filename' => $file->name,
            'length' => strlen($contents),
        ], asForm: true);

        $uploadUrl = (string)($upload['upload_url'] ?? '');

        if (!$this->trusted($uploadUrl, self::UPLOAD_HOSTS)) {
            throw new SlackAttachmentException(__d('crustum/ai_interaction', 'Slack returned an untrusted attachment upload URL.'));
        }

        $form = new FormData();
        $stream = fopen('php://temp', 'r+');

        if (!is_resource($stream)) {
            throw new SlackException(__d('crustum/ai_interaction', 'Unable to prepare the Slack attachment upload.'));
        }

        fwrite($stream, $contents);
        rewind($stream);
        $form->addFile('file', $stream)->filename($file->name);
        fclose($stream);

        $uploadResponse = $this->http->post($uploadUrl, (string)$form, [
            'headers' => ['Content-Type' => $form->contentType()],
            'timeout' => 30,
        ]);

        if ($uploadResponse->getStatusCode() >= 400) {
            throw new SlackException(__d('crustum/ai_interaction', 'Slack attachment upload failed with status [{0}].', $uploadResponse->getStatusCode()));
        }

        $result = $this->api('files.completeUploadExternal', array_filter([
            'files' => [['id' => (string)($upload['file_id'] ?? ''), 'title' => $file->name]],
            'channel_id' => $channelId,
            'thread_ts' => $threadTs,
            'initial_comment' => $caption === null ? null : BlockKit::escape($caption),
        ], fn(mixed $value): bool => $value !== null));

        return new SentRef($this->sharedTimestamp($result, $channelId), $result);
    }

    /**
     * Shared message timestamp.
     *
     * @param array<string, mixed> $result API result.
     * @param string $channelId Channel id.
     * @return string
     */
    protected function sharedTimestamp(array $result, string $channelId): string
    {
        $shares = (array)Hash::get($result, 'files.0.shares', []);

        $timestamp = (string)(Hash::get($shares, "public.{$channelId}.0.ts")
            ?? Hash::get($shares, "private.{$channelId}.0.ts")
            ?? '');

        return $timestamp !== '' ? $timestamp : (string)Hash::get($result, 'files.0.id', '');
    }

    /**
     * Whether a URL belongs to a trusted host pattern.
     *
     * @param string $url URL to check.
     * @param array<int, string> $hosts Trusted host patterns.
     * @return bool
     */
    protected function trusted(string $url, array $hosts): bool
    {
        $parts = parse_url($url);

        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '') {
            return false;
        }

        return array_any($hosts, fn(string $host): bool => fnmatch($host, (string)$parts['host']));
    }

    /**
     * Whether the user is the bot itself.
     *
     * An explicit authorization wins; otherwise the known app and the
     * resolved identity decide.
     *
     * @param string $userId User id.
     * @param string $botId Bot id.
     * @param string $appId App id.
     * @param string $authorizedUserId Authorized user id.
     * @return bool
     */
    protected function isSelf(string $userId, string $botId, string $appId, string $authorizedUserId): bool
    {
        if ($authorizedUserId !== '') {
            return $userId === $authorizedUserId;
        }

        if ($appId !== '' && $appId === $this->appId) {
            return true;
        }

        $this->resolveBotIdentity();

        return ($userId !== '' && $userId === $this->botUserId)
            || ($botId !== '' && $botId === $this->botId)
            || ($appId !== '' && $appId === $this->appId);
    }

    /**
     * Resolve the bot identity.
     *
     * @return void
     */
    protected function resolveBotIdentity(): void
    {
        if ($this->botIdentityResolved) {
            return;
        }

        try {
            $result = $this->api('auth.test', []);
        } catch (SlackException $slackException) {
            Log::warning('Slack bot identity lookup failed: ' . $slackException->getMessage());

            return;
        }

        $this->botIdentityResolved = true;
        $this->botUserId = $this->botUserId !== '' ? $this->botUserId : (string)($result['user_id'] ?? '');
        $this->botId = $this->botId !== '' ? $this->botId : (string)($result['bot_id'] ?? '');
        $this->appId = $this->appId !== '' ? $this->appId : (string)($result['app_id'] ?? '');
    }

    /**
     * Slack API call.
     *
     * @param string $method API method.
     * @param array<string, mixed> $params API parameters.
     * @param bool $asForm Whether to send as form.
     * @param bool $retry Whether to retry rate limited calls.
     * @param string|null $token Token override for Socket Mode handshakes.
     * @return array<string, mixed>
     */
    protected function api(string $method, array $params, bool $asForm = false, bool $retry = true, ?string $token = null): array
    {
        $transportRetries = 0;

        while (true) {
            try {
                $response = $this->http->post('https://slack.com/api/' . $method, $params, [
                    'headers' => [
                        'Authorization' => 'Bearer ' . ($token ?? $this->botToken),
                        'Accept' => 'application/json',
                    ],
                    ...$asForm ? [] : ['type' => 'json'],
                ]);
            } catch (ClientExceptionInterface $exception) {
                throw new SlackException(__d('crustum/ai_interaction', 'Slack API call [{0}] failed: {1}', $method, $exception->getMessage()), $exception->getCode(), previous: $exception);
            }

            /** @var array<string, mixed>|null $result */
            $result = json_decode((string)$response->getBody(), true);

            if ($response->getStatusCode() >= 400) {
                $exception = $this->requestFailed(__d(
                    'crustum/ai_interaction',
                    'Slack API call [{0}] failed with status [{1}] and error [{2}].',
                    $method,
                    $response->getStatusCode(),
                    is_array($result) ? ($result['error'] ?? __d('crustum/ai_interaction', 'unknown error')) : __d('crustum/ai_interaction', 'unknown error'),
                ), $response);

                if ($retry && $transportRetries < 2 && $exception instanceof SlackRateLimitedException && $this->waitsOut($exception)) {
                    $transportRetries++;
                    sleep($exception->retryAfter());

                    continue;
                }

                throw $exception;
            }

            if (is_array($result) && self::isTooLong($result)) {
                throw new InvalidCardException(__d('crustum/ai_interaction', 'Slack API call [{0}] rejected the message as too long.', $method));
            }

            if (!is_array($result) || ($result['ok'] ?? false) !== true) {
                $exception = $this->requestFailed($this->failureMessage($method, $result), $response);

                if ($retry && $exception instanceof SlackRateLimitedException && $this->waitsOut($exception)) {
                    sleep($exception->retryAfter());

                    return $this->api($method, $params, $asForm, false, $token);
                }

                throw $exception;
            }

            return $result;
        }
    }

    /**
     * Failure message for the result.
     *
     * @param string $method API method.
     * @param array<string, mixed>|null $result API result.
     * @return string
     */
    protected function failureMessage(string $method, ?array $result): string
    {
        if (!is_array($result)) {
            return __d('crustum/ai_interaction', 'Slack API call [{0}] failed with error [invalid response].', $method);
        }

        /** @var array<int, string> $details */
        $details = collection((array)($result['errors'] ?? []))
            ->map(fn(mixed $error): string => is_array($error) ? (string)($error['message'] ?? '') : (string)$error)
            ->filter(fn(string $message): bool => $message !== '')
            ->toList();

        return rtrim(__d(
            'crustum/ai_interaction',
            'Slack API call [{0}] failed with error [{1}]. {2}',
            $method,
            $result['error'] ?? __d('crustum/ai_interaction', 'unknown error'),
            implode(' ', $details),
        ));
    }

    /**
     * Failed platform request exception.
     *
     * @param string $message Failure message.
     * @param \Psr\Http\Message\ResponseInterface $response Platform response.
     * @return \Crustum\AiInteraction\Transport\Slack\SlackException
     */
    protected function requestFailed(string $message, ResponseInterface $response): SlackException
    {
        $delay = $this->rateLimitDelay($response);

        return $delay === null
            ? new SlackException($message)
            : new SlackRateLimitedException($message, $delay);
    }

    /**
     * Retry delay for the platform response.
     *
     * @param \Psr\Http\Message\ResponseInterface $response Platform response.
     * @return int|null
     */
    protected function rateLimitDelay(ResponseInterface $response): ?int
    {
        /** @var array<string, mixed>|null $result */
        $result = json_decode((string)$response->getBody(), true);
        $error = is_array($result) ? ($result['error'] ?? null) : null;

        if ($response->getStatusCode() !== 429 && !in_array($error, ['ratelimited', 'rate_limited'], true)) {
            return null;
        }

        return RateLimit::fromHeader($response->getHeaderLine('Retry-After')) ?? RateLimit::FALLBACK;
    }

    /**
     * Whether the attempt waits out the rate limit.
     *
     * @param \Crustum\AiInteraction\Transport\Slack\SlackRateLimitedException $exception Rate limited exception.
     * @return bool
     */
    protected function waitsOut(SlackRateLimitedException $exception): bool
    {
        return $exception->retryAfter() <= $this->maxInlineWait;
    }

    /**
     * Whether the response rejects long messages.
     *
     * @param array<mixed> $response API response.
     * @return bool
     */
    protected static function isTooLong(array $response): bool
    {
        return ($response['error'] ?? null) === 'msg_blocks_too_long';
    }
}
