# CakePHP AiInteraction Plugin

- [Introduction](#introduction)
- [Installation](#installation)
- [Configuration](#configuration)
- [Transport](#transport)
    - [Sending Messages](#sending-messages)
    - [Lookups and History](#lookups-and-history)
    - [Attachments](#transport-attachments)
    - [Rate Limits and Errors](#rate-limits-and-errors)
    - [Webhook Parsers](#webhook-parsers)
    - [Polling and Sockets](#polling-and-sockets)
- [Platform Transports](#platform-transports)
    - [Slack](#transport-slack)
    - [Telegram](#transport-telegram)
    - [GitHub](#transport-github)
    - [GitLab](#transport-gitlab)
    - [RocketChat](#transport-rocketchat)
    - [Teams](#transport-teams)
- [Turn Runner](#turn-runner)
- [Session](#session)
- [Slash Commands](#slash-commands)
    - [Dispatching](#dispatching)
    - [Built-in Commands](#built-in-commands)
    - [Custom Commands](#custom-commands)
    - [Command Input](#command-input)
- [Command Adapters](#command-adapters)
- [Command Interceptor](#command-interceptor)
- [Message Processing](#message-processing)
- [Cards](#cards)
    - [Buttons and Menus](#buttons-and-menus)
    - [Platform Payloads](#platform-payloads)
- [Rich Text](#rich-text)
- [Input History](#input-history)
- [Preferences](#preferences)
- [Session Titles](#session-titles)
- [Stop Signal](#stop-signal)
- [Host Chat Command](#host-chat-command)

<a name="introduction"></a>
## Introduction

The **AiInteraction** plugin gives CakePHP hosts a neutral chat layer:
multi-platform transport, portable cards, slash commands, session titles,
input history, per-user preferences, and a response-stop contract. One
`OutboundMessage` sends through Slack, Telegram, GitHub, Rocket.Chat, and Teams over
webhooks, long-poll, or sockets, and every inbound event arrives as the same
envelope. Hosts render envelopes in their own UI: terminal hosts consume them
through `crustum/ai-tui`, web hosts through the command interceptor. The AI
driver itself lives in `crustum/cakephp-ai`, and this plugin builds on it.
Conversation rows persist in the driver (`DatabaseConversationStore`).

<a name="installation"></a>
## Installation

```bash
composer require crustum/ai-interaction
bin/cake plugin load Crustum/AiInteraction
```

Web hosts provision the preferences table through the plugin manifest
(`manifest install` copies namespaced migrations into the host):

```bash
bin/cake manifest install Crustum/AiInteraction
bin/cake migrations migrate
```

Console hosts using only in-memory or file backends may skip it.

<a name="configuration"></a>
## Configuration

The plugin ships no config file and reads no `AiInteraction.*` keys: table names
are fixed (`ai_preferences`), and conversation tables and connections follow the
driver (`Ai.conversations.*`).

<a name="transport"></a>
## Transport

The transport layer is a neutral API over Slack, Telegram, GitHub,
Rocket.Chat, and Teams. You build one `OutboundMessage` and send it through any platform
client; inbound webhooks and pull envelopes arrive as the same
`InboundEnvelope`. The layer stands alone. Consume the clients
and parsers directly from your own code.

| Platform | Webhook path | No public URL mode |
| --- | --- | --- |
| Slack | `SlackClient` + webhook parser | `SlackSocketMode` socket |
| Telegram | `TelegramClient` + webhook parser | `TelegramPoll` long-poll |
| GitHub | `GithubClient` + webhook parser | Webhook only |
| GitLab | `GitLabClient` + webhook parser | Webhook only |
| RocketChat | `RocketChatClient` + message parser | `RocketChatSocket` DDP socket |
| Teams | `TeamsClient` + webhook parser | Webhook only |

Every client implements `TransportInterface` (`send`, `edit`, `delete`) and
adds only the `Supports*` contracts its platform has:

| Client | Extra capabilities |
| --- | --- |
| `SlackClient` | Attachments, Channels, DirectMessages, History, Reactions, Statuses, Users |
| `TelegramClient` | Attachments, Channels, Reactions, Statuses |
| `GithubClient` | Channels, History, Reactions, Users |
| `GitLabClient` | Channels, History, Reactions, Users |
| `RocketChatClient` | DirectMessages, History |
| `TeamsClient` | Statuses |

<a name="sending-messages"></a>
### Sending Messages

Point a `Target` at the conversation and send text, a card, or both. The
returned `SentRef` carries the platform message id for later edits:

```php
use Crustum\AiInteraction\Transport\Contract\OutboundMessage;
use Crustum\AiInteraction\Transport\Contract\Target;

$sent = $client->send(new Target('C123', '1700.0'), OutboundMessage::text('Hello'));
$sent->id; // platform message handle

$client->edit(new Target('C123'), $sent->id, OutboundMessage::text('Hello again'));
$client->delete(new Target('C123'), $sent->id);
```

`Target` holds the platform address (channel, chat, room, or repository) with
an optional thread scope. `OutboundMessage` holds optional text, an optional
card, optional attachments, an ephemeral recipient, and a status hint.

<a name="lookups-and-history"></a>
### Lookups and History

Look up the people and places around a conversation through the capability
methods. Each pair answers by id or by name:

```php
$user = $client->getUser('U123');
$channel = $client->findChannel('general');
```

`openDirectMessage()` opens a direct-message channel and returns its id, while
`mention()` formats a user mention for the platform. History reads newest
last and paginates with the cursor the platform hands back:

```php
foreach ($client->listMessages(new Target('C123'), limit: 50) as $envelope) {
    // InboundEnvelope items, newest last
}
```

<a name="transport-attachments"></a>
### Attachments

Inbound envelopes carry `AttachmentRef` identity only: id, URL, MIME type,
name, and size. Fetch the bytes through the client with explicit limits:

```php
$bytes = $client->downloadAttachment($envelope->attachments[0], maxBytes: 10485760, timeout: 30);
```

Send files from memory, disk, or an already-hosted URL with an optional
caption:

```php
use Crustum\AiInteraction\Transport\Contract\OutboundAttachment;

$client->sendAttachment(
    new Target('C123'),
    new OutboundAttachment(name: 'report.pdf', mimeType: 'application/pdf', path: '/tmp/report.pdf'),
    caption: 'This week in numbers',
);
```

<a name="rate-limits-and-errors"></a>
### Rate Limits and Errors

Catch `TransportException` to handle every platform failure through one type.
Each client sleeps through rate-limit delays of up to 5 seconds and retries
once. Longer waits surface as a `RateLimited` exception carrying the delay the
platform asked for:

```php
use Crustum\AiInteraction\Transport\Contract\RateLimited;
use Crustum\AiInteraction\Transport\Contract\TransportException;

try {
    $client->send($target, $message);
} catch (RateLimited $limited) {
    $seconds = $limited->retryAfter();
} catch (TransportException $failed) {
    // SlackException, TelegramException, GithubException, GitLabException, RocketChatException, TeamsException
}
```

Each platform throws its own exception type, and request failures carry the
raw response for debugging.

<a name="webhook-parsers"></a>
### Webhook Parsers

Parsers verify the platform signature and turn the payload into neutral
envelopes. Read the sender, the address, and the plain agent-ready text
straight off the envelope:

```php
$parser->verify($body, $timestamp, $signature, $secret);

foreach ($parser->parse($payload) as $envelope) {
    $envelope->user->id; // sender, with username, name, isBot, isSelf
    $envelope->target; // Target with channel and thread scope
    $envelope->text; // plain text, platform markup already parsed
    $envelope->attachments; // AttachmentRef list
    $envelope->action; // button-click data, when the event is one
    $envelope->reaction; // reaction data, when the event is one
}
```

Telegram parsers also spot slash commands, strictly by the platform command
entity. Plain `/`-text stays an ordinary message. Slack answers platform
challenges inline and reads slash commands from their out-of-band payload.
GitHub checks the signature and never yields commands: issues and comments
stay messages. GitLab verifies the secret token or signing signature and
never yields commands: issue and merge request notes stay messages with
discussion scope. RocketChat compares the webhook token and reads every
leading-`/` text as a command, while its message parser drops room
bookkeeping such as join and leave notices and maps thread replies through
their thread scope. Teams verifies the bearer JWT and sends only channel and
group chat messages that mention the bot: the parser removes the bot own
mention from the text and turns mentions of other people into `@Name`.

<a name="polling-and-sockets"></a>
### Polling and Sockets

Poll and socket transports return the same envelopes as webhooks, so the same
bot code serves both. The connection opens lazily and
reconnects with backoff, and acknowledged envelopes arrive once:

```php
$poll = new TelegramPoll($client, $parser, offset: 0, startedAt: time());

foreach ($poll->receive(timeoutSeconds: 30) as $envelope) {
    // same InboundEnvelope shape as webhooks
}
```

Telegram long-poll advances the offset past every update it sees and drops
updates that predate the session. `SlackSocketMode` acks each envelope on
read; open its URL through the Slack client with an `xapp-` token.
`RocketChatSocket` watches rooms over DDP. Subscribe to more rooms any time
and read them all through one call.

<a name="platform-notes"></a>
### Platform Notes

<a name="platform-transports"></a>
## Platform Transports

Each platform pairs one client with one parser. Build both, verify the
webhook, and parse the payload. The rest is the shared contracts above.
The host stores tokens and serves the public URL.

<a name="transport-slack"></a>
### Slack

```php
use Crustum\AiInteraction\Transport\Slack\SlackClient;
use Crustum\AiInteraction\Transport\Slack\SlackWebhookParser;

$client = new SlackClient($botToken);
$parser = new SlackWebhookParser($botUserId, $botId, $appId);

if (!$parser->verify($body, $timestamp, $signature, $secret)) {
    return;
}

foreach ($parser->parse($payload) as $envelope) {
    // app mentions, channel messages, edits, deletions, reactions, actions, commands
}
```

`createInlineResponse()` answers Slack challenges and slash commands inline.
Post Markdown directly with `postMarkdown()`, whisper to one user with
`postEphemeral()`, and seed a known identity with `seedIdentity()` so history
reads skip a second lookup. Behind a firewall, pass an `xapp-` app token to
the client and read through `SlackSocketMode` instead: the same parser reads
socket envelopes, and each envelope is acked on read.

<a name="transport-telegram"></a>
### Telegram

```php
use Crustum\AiInteraction\Transport\Telegram\TelegramClient;
use Crustum\AiInteraction\Transport\Telegram\TelegramWebhookParser;

$client = new TelegramClient($botToken);
$parser = new TelegramWebhookParser($botUsername, $client);

if (!$parser->verify($secret, $providedToken)) {
    return;
}

foreach ($parser->events($update) as $envelope) {
    // messages, edits, channel posts, callbacks, reactions
}
```

`isCommand()` and `parseCommand()` spot slash commands. Answer button taps
with `answerCallback()`, send prebuilt HTML with `sendHtml()`, and check or
drop the webhook with `getWebhookInfo()` and `deleteWebhook()`. Without a
public URL, poll instead:

```php
use Crustum\AiInteraction\Transport\TelegramPoll\TelegramPoll;

$poll = new TelegramPoll($client, $parser, offset: 0, startedAt: time());

foreach ($poll->receive(timeoutSeconds: 30) as $envelope) {
    // identical shape to webhook envelopes
}
```

The poll advances the offset past every update it sees and drops updates that
predate the session. A 409 conflict means another consumer holds the updates:
drop the webhook with `deleteWebhook()` before polling.

<a name="transport-github"></a>
### GitHub

```php
use Crustum\AiInteraction\Transport\Github\GithubClient;
use Crustum\AiInteraction\Transport\Github\GithubWebhookParser;

$client = new GithubClient([
    'appId' => $appId,
    'privateKey' => $privateKey,
    'webhookSecret' => $secret,
]);
$parser = new GithubWebhookParser($client);

if (!$client->verify($body, $signature)) {
    return;
}

foreach ($parser->parse($payload) as $envelope) {
    // issue, comment, and review-comment events
}
```

GitHub offers webhooks and REST, so there is no poll mode. The channel
is the repository and the thread is the issue or pull request; review threads
arrive with their own scope. The parser remembers each installation id
itself. Post raw comment bodies with `sendRaw()`, mint an installation token
for another client acting as your bot with `installationToken()`. Ask each
time instead of storing: tokens expire. Test mentions with `isMention()`.

<a name="transport-gitlab"></a>
### GitLab

```php
use Crustum\AiInteraction\Transport\GitLab\GitLabClient;
use Crustum\AiInteraction\Transport\GitLab\GitLabWebhookParser;

$client = new GitLabClient([
    'apiUrl' => $apiUrl,
    'token' => $token,
    'webhookSecret' => $secret,
]);
$parser = new GitLabWebhookParser($client);

if (!$parser->verify($body, $webhookId, $timestamp, $signature, $tokenHeader)) {
    return;
}

foreach ($parser->parse($payload) as $envelope) {
    // issue and merge request notes, discussion notes, award emoji
}
```

GitLab offers webhooks and REST, so there is no poll mode. The channel
is the project and the thread is the issue or merge request; discussion
notes arrive with their own scope. System, internal, and confidential
notes are filtered, award emoji map onto reactions, and edits arrive as
updated envelopes. Post raw note bodies with `sendRaw()`, mention a user
with `mention()`, and test mentions with `isMention()`. Private-token
auth means there is no installation flow: one token serves every project
it can read.

<a name="transport-rocketchat"></a>
### RocketChat

```php
use Crustum\AiInteraction\Transport\RocketChat\RocketChatClient;
use Crustum\AiInteraction\Transport\RocketChat\RocketChatWebhookParser;

$client = new RocketChatClient($serverUrl, $userId, $authToken);
$parser = new RocketChatWebhookParser();

if (!$parser->verify($payload, $token)) {
    return;
}

if ($envelope = $parser->parse($payload, $client->botUserId())) {
    // top-level message or thread reply through its thread scope
}
```

The message parser drops room bookkeeping such as join and leave notices.
Verify credentials with `me()`, log in with `login()`, and discover rooms
with `listRooms()`, `listDirectRooms()`, and `listDiscussions()`. Without a
public URL, watch rooms over DDP:

```php
use Crustum\AiInteraction\Transport\RocketChatSocket\RocketChatSocket;

$socket = new RocketChatSocket($serverUrl, $userId, $authToken, room: 'all');
$socket->subscribe($roomId);

foreach ($socket->receive(timeoutSeconds: 30) as $envelope) {
    // identical shape to webhook envelopes
}
```

<a name="transport-teams"></a>
### Teams

```php
use Crustum\AiInteraction\Transport\Teams\TeamsClient;
use Crustum\AiInteraction\Transport\Teams\TeamsWebhookParser;

$client = new TeamsClient([
    'clientId' => $clientId,
    'clientSecret' => $clientSecret,
    'tenantId' => $tenantId,
]);
$parser = new TeamsWebhookParser($client);

if (!$parser->verify($token, $payload)) {
    return;
}

foreach ($parser->parse($payload) as $envelope) {
    // personal chats, channel reply chains, Adaptive Card submits
}
```

Teams offers webhooks and REST, so there is no poll mode. The channel
is the conversation id and the thread is the reply chain after
`;messageid=`. Personal chats arrive as direct messages. Post Markdown
with `sendMarkdown()`, cards render as Adaptive Cards, and typing runs
through `updateStatus()`.

<a name="turn-runner"></a>
## Turn Runner

Turns are the central flow: every submitted input becomes one turn. Slash
commands dispatch to turn outcomes, plain text records history and streams
driver events untouched. `TurnRunner` runs one turn as a single iterable. Service outcomes surface
as values: `TurnNotice`, `TurnSelection`, `TurnTask`, `TurnConversation`,
`TurnStopped`. A `TurnTask` carries text the host runs as the next turn input
instead of rendering it. The terminal state returns from iteration:

```php
use Crustum\AiInteraction\InteractionCommand\TurnResult;

$turn = $runner->run($input);

foreach ($turn as $item) {
    // StreamEvent items render as-is; Turn* values drive UI effects.
}

$result = $turn->getReturn();
$result->stopped; // Esc was requested mid-turn
$result->interrupted; // paused for approval results
$result->usage; // metered token usage, null when no agent run produced any
```

> **Note:** generators are single-use, iterate them once, then read `getReturn()`.
> Breaking out early abandons the turn with no result.

Service outcomes arrive as values while the turn runs. Read them to drive your UI: `TurnNotice` carries display text with a `notice`, `warning`, or `error` kind; `TurnSelection` carries the pending `Selection` request; `TurnTask` carries text your loop runs as the next turn input; `TurnConversation` carries the selected conversation identifier; `TurnStopped` marks a requested stop.

Interruption is cooperative: `requestInterruption()` records a stop,
`wasInterrupted()` reads it, and the flag clears on every `run()` start.
A requested stop surfaces at the next streamed event boundary; the agent
stream also receives the shared stop predicate for the driver to poll between
chunks. A driver read blocked with no events flowing cannot observe the stop
until the read unblocks. Aborting the transport read itself is the
driver's responsibility.
`ConversationMessages` supplies display messages for history sync from the driver
store:

```php
use Crustum\AiInteraction\InteractionCommand\ConversationMessages;

$messages = (new ConversationMessages($store, $conversationId))->messages();
```

Hosts extend the turn without forking it through three seams, all driver types
only. The pre-turn transform rewrites the submitted input first:

```php
$turns = new TurnRunner(
    $interceptor,
    $adapter,
    $agent,
    $history,
    $stop,
    preTurn: static fn(string|CommandInput $input): string|CommandInput => $input,
    preStream: static fn(UserMessage $message): ?string => null, // notice text vetoes the run
    postTurn: static function (TurnResult $result): void {},
);
```

Returning notice text from the pre-stream gate skips the agent run and yields
it as a warning; the post-turn hook observes every terminal turn state,
including command-only turns.

<a name="session"></a>
## Session

`Session` owns one current conversation identifier and applies it to the adapter
and the answering agent together, so hosts never bind them separately:

```php
use Crustum\AiInteraction\Session\Session;

$session = new Session($adapter);
$session->boot(); // rebind selected, continue latest, or start fresh
$session->id(); // current identifier
$session->clear(); // fresh conversation on both sides
$session->resume($id); // stored conversation on both sides
```

`boot()` continues the participant's latest conversation on a restart instead of
orphaning history in a new row. Selecting or starting through the adapter always
continues a remembering agent on the same identifier, keeping history sync and
turn persistence on one row.

<a name="slash-commands"></a>
## Slash Commands

<a name="dispatching"></a>
### Dispatching

Mount commands in order; the first exact identifier wins. Dispatch admits the
command, runs it with the preserved raw value, then completes through the adapter.
Unknown identifiers complete as `unknown` without admission; refused admission
returns `null` without dispatch or completion. Exceptions from admission or
completion propagate to the caller and are never retried as command failures:

```php
use Crustum\AiInteraction\InteractionCommand\ClearCommand;
use Crustum\AiInteraction\InteractionCommand\Commands;
use Crustum\AiInteraction\InteractionCommand\HelpCommand;
use Crustum\AiInteraction\InteractionCommand\LeaveCommand;
use Crustum\AiInteraction\InteractionCommand\ResumeCommand;

$commands = (new Commands())->addCommand([
    new ClearCommand(),
    new HelpCommand(),
    new LeaveCommand(),
    new ResumeCommand(),
]);

$commands->run('/resume', '', $adapter);
```

Unknown identifiers complete as `unknown` without admission. Refused admission
returns `null` without dispatch or completion. Command failures keep the original
exception on the execution outcome while the dispatcher stays usable. Mounted
identifiers must start with a slash.

Commands also run on plain bots. A minimal `BotAdapterInterface` covers
notices, admission, completion, and the command listing, enough for stateless
commands such as `/help`. Commands implementing `BotCommandInterface` run on
both minimal and full adapters: the full `CommandAdapterInterface` extends
the minimal one, so a full adapter passes everywhere a minimal is expected.
Other commands need the full `CommandAdapterInterface`; on a minimal adapter
they report a failed execution.

`CommandExecution` is a technical outcome, not a domain result: `completed` means
the invocation returned, while a requested selection or agent response may still
be pending. Command failures do not roll back effects already performed.

<a name="built-in-commands"></a>
### Built-in Commands

- `/clear` starts a fresh conversation, keeping the replaced row where it is stored.
- `/help` lists mounted commands through the adapter.
- `/exit` requests the adapter to stop its interaction. The stateful
  built-ins (`/clear`, `/resume`, `/exit`) need the full adapter, since
  stopping, stores, and selections live outside the minimal bot contract.
- `/resume` continues a stored conversation after an ownership check, or requests
  a conversation selection when invoked without a key. With no stored conversations
  it warns instead of selecting.

Each built-in accepts a custom slash-prefixed name:

```php
new HelpCommand('/guide');
new LeaveCommand('/quit');
```

> **Note:** `HelpCommand` and `LeaveCommand` are concurrent commands: adapters may
> admit them while the agent is working.

<a name="custom-commands"></a>
### Custom Commands

```php
use Crustum\AiInteraction\InteractionCommand\CommandAdapterInterface;
use Crustum\AiInteraction\InteractionCommand\CommandInterface;

final readonly class ReviewCommand implements CommandInterface
{
    public function name(): string
    {
        return '/review';
    }

    public function describe(): string
    {
        return 'Reviews the current conversation.';
    }

    /** @param CommandAdapterInterface<mixed> $adapter */
    public function run(CommandAdapterInterface $adapter, string $value): void
    {
        $adapter->notify('Reviewing: ' . $value);
    }
}
```

Commands resolving to task input call `$adapter->requestTask($text)` instead
of notifying: the text surfaces as a `TurnTask` outcome for the host loop to
run, never as chat text. Pass an `$origin` label (`requestTask($text,
'/review')`) to show where the task came from. The host renders a `❯ /review`
line instead of the text; without it the turn runs silently.
```

Commands for plain bots implement `BotCommandInterface`, widening the adapter
to the minimal contract:

```php
use Crustum\AiInteraction\InteractionCommand\BotAdapterInterface;
use Crustum\AiInteraction\InteractionCommand\BotCommandInterface;

final readonly class PingCommand implements BotCommandInterface
{
    public function name(): string
    {
        return '/ping';
    }

    public function describe(): string
    {
        return 'Answers with pong.';
    }

    public function run(BotAdapterInterface $adapter, string $value): void
    {
        $adapter->notify('pong');
    }
}
```

Commands needing host state beyond the minimal adapter add the
`StatefulCommandInterface` marker. The marker adds no methods and leaves the
stateless path untouched. Routers spotting it build a thread-scoped stateful
adapter. Locking stays with the caller: taking
another thread lock inside a command nests on the same key.

<a name="command-input"></a>
### Command Input

`CommandInput` carries a dispatched identifier with its raw value, preserving
option values exactly as offered by selections:

```php
use Crustum\AiInteraction\InteractionCommand\CommandInput;

$input = new CommandInput('/resume', 'stored-key');
$input->identifier; // '/resume'
$input->value; // 'stored-key'
```

Turns accept `string|CommandInput`.

<a name="command-adapters"></a>
## Command Adapters

Adapters supply the presentation-independent invocation lifecycle: admission,
completion output, `notify`/`warn`/`error` messaging, agent prompts, selection
requests, the answering agent, the selected conversation, mounted commands, the
driver conversation store, the preference store, participant context and stop.

`CakeCommandAdapter` is the request-scoped host adapter. Completion returns
response data instead of rendering anything:

```php
$response = $commands->run('/help', '', $adapter);
// [
//     'identifier' => '/help',
//     'status' => 'completed',
//     'error' => null,
//     'notices' => [...],
//     'warnings' => [...],
//     'errors' => [...],
//     'selection' => null,
//     'stopped' => false,
//     'conversationId' => '...',
// ]
```

`startConversation()` stores a fresh driver row for the adapter participant and
selects it. `useConversation()` only selects conversations belonging to the
participant. `conversationSummaries()` lists owned conversations, newest first.

The `errors` list holds expected failures reported by commands; the singular
`error` field holds the dispatch exception message, if any.

<a name="command-interceptor"></a>
## Command Interceptor

Hosts route `/`-prefixed input through commands before agent runs, preserving the
raw value after the identifier. Ordinary input bypasses dispatch with `null`:

```php
use Crustum\AiInteraction\InteractionCommand\CommandInterceptor;

$interceptor = new CommandInterceptor($commands);
$output = $interceptor->intercept($input, $adapter);

if ($output === null) {
    // Ordinary input: continue to the agent flow.
}
```

<a name="message-processing"></a>
## Message Processing

`UserMessageProcessorInterface` transforms complete user messages in two
directions: `forAgent()` prepares ordinary submitted input before it enters the
agent flow (commands and their prepared prompts bypass it; throwing rejects the
submission), while `forDisplay()` projects a message for rendering without
changing saved history. Both return a new message and must not modify the input.
Repeated display calls with the same message must produce the same view; display
need not reverse preparation:

```php
use Crustum\AiInteraction\Message\UserMessageProcessors;

$processing = (new UserMessageProcessors())->addProcessor([$first, $second]);
$prepared = $processing->forAgent($submitted);
$display = $processing->forDisplay($prepared);
```

Preparation applies processors in registration order, display in reverse order.
An empty pipeline returns an unchanged copy. `UserMessageFactory` builds user
messages from generic messages (`fromMessage()`, passing user messages through)
and from `{role, content}` arrays (`fromArray()`); other roles are rejected.

<a name="cards"></a>
## Cards

Cards are structured messages that every transport renders natively. Slack
receives Block Kit blocks. Telegram receives text with an inline keyboard.
GitHub and GitLab receive GitHub Flavored Markdown. Teams receives Adaptive Cards.
RocketChat receives UIKit blocks
with attachments and a text fallback. Build them from the neutral `Card`
model and send them inside an `OutboundMessage`. Each transport renders the
same card on its own:

```php
use Crustum\AiInteraction\Card\Actions;
use Crustum\AiInteraction\Card\Button;
use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Card\Field;
use Crustum\AiInteraction\Card\Fields;
use Crustum\AiInteraction\Card\Image;
use Crustum\AiInteraction\Card\Section;
use Crustum\AiInteraction\Card\Text;
use Crustum\AiInteraction\Transport\Contract\OutboundMessage;
use Crustum\AiInteraction\Transport\Contract\Target;

$card = Card::new('Order #123')
    ->withSubtitle('Needs review')
    ->withChildren(
        Text::new('**Total:** $42.00'),
        Image::new('https://example.com/thumb.png', 'Order thumbnail'),
        Fields::new(Field::new('Status', 'Pending')),
        Section::new(Text::new('Ship today?')),
        Actions::new(
            Button::new('approve')->withLabel('Approve'),
            Button::new('reject')->withLabel('Reject'),
        ),
    )
    ->withFallback('Order #123 needs review');

$sent = $client->send(new Target('C123'), OutboundMessage::card($card));
```

Use `::new()` factories. Elements are immutable: every `with*` method clones
and returns a new instance. `Text::new($text)` takes text only; call
`->asRaw()` for unescaped mode. `fallbackText()` resolves from the explicit
value, then the title, then the first non-empty child. Empty titles, subtitles,
and fallbacks fail validation with `InvalidCardException`, as do empty
`Actions` groups, empty option labels, and non-HTTPS callback URLs.

| Element | Use for |
| --- | --- |
| `Text` | A paragraph, markdown by default |
| `Image` | An image with alt text |
| `Fields` with `Field` | Short label-value pairs |
| `Table` | Headers, rows, and a caption |
| `Section` | Grouped elements |
| `Divider` | A visual separator |
| `Link` | An inline link |
| `Actions` | Up to 25 controls in a row |
| `Button` | A clickable button |
| `LinkButton` | A button opening a URL |
| `Select` | A menu with up to 100 options |
| `RadioSelect` | A menu with up to 10 options |

Tables hold up to 20 columns and 100 rows with a header-count match, and menu
option text stays within 75 characters.

RocketChat renders the same card three ways at once. Static content becomes
UIKit blocks. Tables and field groups become message attachments. Everything
else folds into the message text through its fallback, so every element stays
visible.
`Actions` render as a numbered reply list: reply with the number to run that
action.

<a name="buttons-and-menus"></a>
### Buttons and Menus

`Button::new($id)` defaults the label to the id; use `withLabel()` and
`withValue()` to set them. `primary()` and `danger()` mark the button style.
Menu choices come back with the menu id and the selected option value:

```php
use Crustum\AiInteraction\Card\Actions;
use Crustum\AiInteraction\Card\Select;

Actions::new(
    Select::new('priority')
        ->withPlaceholder('Choose a priority')
        ->option('High', 'high')
        ->option('Low', 'low'),
);
```

Slack renders `Select` as a dropdown menu and `RadioSelect` as radio buttons.
Telegram renders each option as a button, Teams renders `Select` as a dropdown
and `RadioSelect` as radio buttons with a submit button, and GitHub and GitLab
render the options as text. Each transport reports button clicks and menu choices as action data on
the inbound envelope; turning them into turns is the host's job.

<a name="platform-payloads"></a>
### Platform Payloads

When you need platform-specific formatting beyond what `Card` provides, pass
the transport name and raw payload to `withRaw`. Other transports still render
the standard card:

```php
Card::new('Release notes')
    ->withChildren(Text::new('Version 2.0 has shipped.'))
    ->withRaw('slack', ['blocks' => [
        ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '*Version 2.0* has shipped.']],
    ]]);
```

For GitHub, put the comment Markdown in the raw payload `body` key:

```php
->withRaw('github', ['body' => "> [!TIP]\n> **Version 2.0** has shipped."]);
```

For GitLab, put the note Markdown in the raw payload `body` key:

```php
->withRaw('gitlab', ['body' => 'Version 2.0 has shipped.']);
```

For Teams, pass the Adaptive Card itself as the raw payload:

```php
->withRaw('teams', [
    'type' => 'AdaptiveCard',
    'version' => '1.5',
    'body' => [['type' => 'TextBlock', 'text' => '**Version 2.0** has shipped.', 'wrap' => true]],
]);
```

<a name="rich-text"></a>
## Rich Text

Agent markdown stays portable until rendering. Wrap it in `Markdown` and let
each transport convert it to its own dialect:

```php
use Crustum\AiInteraction\Markdown;

$message = OutboundMessage::text((string)Markdown::new('**Total:** $42.00'));
```

Every dialect guards fenced code first, so nothing inside a code block is
treated as markup, then converts inline code, links, bold, headings, and
bullets, then restores the guarded blocks:

| Transport | Converter | Result |
| --- | --- | --- |
| Slack | `Slack\Format\Markdown::toMrkdwn()` | `mrkdwn`, blocks capped at 50 with 3000-character text |
| Telegram | `Telegram\Format\Html::toTelegramHtml()` | HTML, the streaming-safe default |
| Telegram | `Telegram\Format\MarkdownV2::render()` | MarkdownV2 with reserved-character escaping |
| RocketChat | `RocketChat\Format\Markdown::toRocketChat()` | Passthrough with pipe tables as fenced code |
| GitHub | `Github\Format\Markdown::render($card)` | GitHub Flavored Markdown, capped at 262144 bytes |
| GitLab | `GitLab\Format\Markdown::render($card)` | GitLab Flavored Markdown, capped at 1048576 bytes, `@` mentions untouched |
| Teams | `Teams\Format\Markdown::toTeams()` | Plain text or markdown with `<at>` mentions |

On GitHub, plain strings post literally. Send a `Markdown` instance to format
a comment or mention a user. On GitLab, plain strings post literally. Send a
`Markdown` instance to format a note; GitLab renders `@` mentions natively,
so they pass through untouched. On Teams, plain strings post as plain text. Send
a `Markdown` instance to format a message or mention a user. Each dialect also parses back to plain text for
the agent.

<a name="input-history"></a>
## Input History

`InputHistory` records submitted text (including command syntax, never generated
prompts), navigates older/newer with draft restoration, and scopes every
participant to its own document:

```php
use Crustum\AiInteraction\InputHistory\InputHistory;
use Crustum\AiInteraction\Storage\FileStorage;

$history = new InputHistory(new FileStorage($directory), 'users', $userId);
$history->record(new UserMessage($line));
$older = $history->older();
$newer = $history->newer();
```

Blank inputs are ignored and consecutive exact duplicates collapse.

The same instance optionally provides recall navigation with an in-memory draft;
only the input sequence is shared, positions and drafts stay per instance:

```php
$recalled = $history->older(new UserMessage('Unsubmitted draft'));
$newer = $history->newer(); // Restores the draft past the newest input.
$history->isNavigating();
$history->leave(); // Discards the navigation position and saved draft.
```

Record original submissions, including command syntax; never record prompts
generated by commands. A web frontend can use only `entries()` and navigate
locally without a backend call for each key.

<a name="preferences"></a>
## Preferences

Both backends share `ConfigurationStoreInterface` with identical typed semantics:
the fallback selects the exact PHP type, and a `null` fallback requests a
non-empty string or `null`.

```php
$store->write('model', 'chosen-model');
$store->read('model', 'default-model'); // 'chosen-model'
$store->read('temperature', 0.0); // float or 0.0
$store->delete('model');
$store->entries(); // all participant preferences
```

Keys are literal strings, not paths or nested expressions. Integer and float are
distinct types with no coercion, and `'0'`, `0`, `0.0`, `false` and `[]` stay valid
for their types. Reads never repair stored data; returned arrays are detached,
so later mutations need an explicit write. Storage failures propagate to the
caller. The DB backend returns entries in key order.

- `ConfigurationStore` persists JSON documents per user (in-memory default, file
  storage for console hosts).
- `DbConfigurationStore` persists rows in `ai_preferences`
  (`participant_type`, `participant_id`, `pref_key`) for web hosts.

<a name="session-titles"></a>
## Session Titles

`SessionTitleGenerator` projects conversation text and asks any agent for a title,
returning `null` when no topic emerged or the conversation is empty (without
calling the agent):

```php
use Crustum\AiInteraction\Agent\SessionTitleAgent;
use Crustum\AiInteraction\Session\SessionTitleGenerator;

$title = (new SessionTitleGenerator(new SessionTitleAgent(), $messages))->generate();
```

`SessionTitleAgent` carries fixed instructions plus a nullable 80-character title
schema; `SessionTitleResult` holds the optional title. The host decides when to
run generation (for example after successful turns) and persists the title on the
driver conversation row; provider errors propagate to the host.

<a name="stop-signal"></a>
## Stop Signal

`StopSignal` is a shared stop flag under a host-chosen key, visible across
processes. Streaming loops poll it between chunks:

```php
use Crustum\AiInteraction\Interruption\StopSignal;

$signal = new StopSignal($storage, 'turn');
$signal->request();
$signal->isRequested(); // true
$signal->clear();

$shouldStop = $signal->stopCallback($onPoll, 0.01);
$shouldStop(); // true once, then clears itself
```

> **Note:** the flag alone does not abort in-flight provider calls. Aborting
> streaming reads is the driver's responsibility; the flag observes stops between
> chunks and turns.

Clear the signal before streaming and request it to stop. Separate endpoints (or
keyboard handlers) share storage at the same location under the same
application-chosen key. Web hosts need separate server workers so both run
concurrently. Use a conversation key when turns run serialized; concurrent
streams need different keys, otherwise a late stop can hit the new response:

```php
use Crustum\AiInteraction\Interruption\StopSignal;
use Crustum\AiInteraction\Storage\FileStorage;

$stopSignal = new StopSignal(new FileStorage('/app/interaction-state'), $chatId);
$stopSignal->clear();

foreach ($agent->stream($prompt, stopCheck: $stopSignal->stopCallback()) as $event) {
    // Render events; the driver closes the transport on stop.
}
```

The callback reads storage at most once per interval (default 0.01 seconds).
There is no background task. An optional hook runs before each check, letting a
terminal host yield to input processing. Invoking the callback consumes a
requested stop; `isRequested()` only reads. Repeated requests and clears are
idempotent, and constructing the signal writes nothing. Wire the callback as the
driver stop predicate (`stream()` takes it directly); without it the flag is
only observed between chunks and turns.

Limits: this stops an HTTP response, not a whole tool-using turn. Local tools
continue and follow-up inference can start. A stop cannot abort a blocked read,
and remote billing cancellation is not guaranteed. Storage failures propagate
to the host. An unconsumed flag remains until cleared before the next stream.

<a name="host-chat-command"></a>
## Host Chat Command

`bin/cake ai agent` runs a readline chat loop with history, slash dispatch and a
blocking agent flow:

```bash
bin/cake ai agent --agent="App\Ai\Agents\Assistant" --user=7 --type=users
```

`/exit` (or end of input) ends the session with a success exit code.
