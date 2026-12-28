# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.1.1]

### Fixed

- GitLab emoji reactions: awarding and revoking an emoji on a note now produce distinct event ids (`GitLabWebhookParser`). Both directions previously shared the same id, so downstream consumers could not tell an award from a revoke by event id alone.
- GitLab webhook verification fails closed when a signing token is configured (`GitLabClient`). Deliveries that cannot be verified against the configured token are now rejected instead of being accepted.
- GitHub API request paths now encode interpolated segments (`GithubClient`). Values containing separators or other unsafe characters no longer break the request path or silently address a different endpoint.
- Slack webhook parsing falls back to the seeded bot identity when no bot user is resolved (`SlackWebhookParser`). Messages from the seeded bot are no longer misattributed or dropped during mention handling.
- Teams envelope timestamps keep their fractional seconds (`TeamsWebhookParser`). Timestamps were cast to whole seconds and discarded sub-second precision; the microsecond component is now preserved for downstream mappers.

## [1.1.0]

### Added

- Transport layer for multi-platform messaging: build text, cards, and attachments once and send, edit, or delete them on Slack, Telegram, GitHub, GitLab, Rocket.Chat, and Teams. Addresses carry channel plus thread scope, sends return a platform handle for later edits, and each client only exposes what its platform supports (channels, histories, reactions, users, and the like). Short rate-limit pauses are retried once; longer waits surface as a retry-after failure instead of a generic error.
- Slack transport behind webhooks or sockets: verify signatures and read app mentions, channel messages, edits, deletions, reactions, button clicks, menu choices, and slash commands as the same envelope. Answers challenges inline, posts formatted or ephemeral messages, and switches to Socket Mode with per-envelope acks when there is no public URL.
- Telegram transport behind webhooks or long-poll: read messages, edits, channel posts, button taps, and reactions as the same envelope, and spot slash commands from command entities so plain `/`-text stays a message. Answers callbacks, sends prebuilt HTML, manages webhook state, and polls with automatic offset advance and pre-session filtering; a second consumer holding the updates surfaces as a conflict telling the host to drop the webhook before polling.
- GitHub transport for issues and reviews: issue, comment, and review-comment events arrive as messages with the repository as the channel and the issue or pull request (plus review threads) as the thread. Remembers installation ids, mints expiring per-installation tokens, posts raw comment bodies, tests mentions, and verifies webhook signatures.
- GitLab transport for notes: issue and merge-request notes arrive as messages with the project as the channel and the issue or merge request (plus discussions) as the thread. Filters system, internal, and confidential notes, maps award emojis onto reactions, delivers edits as updates, and posts raw note bodies with user-mention resolution under private-token auth.
- Rocket.Chat and Teams transports with native rendering: watch rooms over DDP and subscribe at any time, or verify tokens and read top-level versus thread-reply messages. Teams only wakes on messages that mention the bot, strips its own mention, rewrites other mentions, routes personal chats as direct messages, renders cards as Adaptive Cards, and reports typing state.
- Card DTOs for portable structured messages: compose titles, text, images, label-value groups, tables, sections, links, and button or menu rows once and get Block Kit on Slack, keyboards on Telegram, Markdown on GitHub and GitLab, Adaptive Cards on Teams, and UIKit blocks with attachment and text fallback on Rocket.Chat. Button and menu clicks come back as action data for the host to turn into turns; validation rejects empty titles and malformed controls, and a per-platform raw payload escapes the shared model when needed.
- Markdown rendering per transport: write one Markdown source and let each transport convert headings, bold, links, code, and lists into its own dialect while leaving fenced code untouched, with plain-text parsing on the way back so the agent always reads the same shape.
- Slash commands on plain bots without an agent: stateless commands such as `/help` run against a minimal four-method adapter instead of a faked full adapter with a dummy agent. Routers spot a marker for dialog-state commands and build a thread-scoped adapter for them, and a stateful command mounted on a minimal bot reports a failed execution instead of leaking a type error.
- Narrower adapter roles: the full adapter contract is now a composite of bot, conversation-scope, selection, agent-flow, loop-control, and preference roles, so new code typehints only the capability it uses while full adapters keep passing everywhere the minimal one is expected.

### Changed

- User-facing command, selection, titling, and validation text is now translatable, with the resume fallback using the translated new-conversation title.
- The plugin registers a default `ai_interaction` file cache so stop signals and transport state work without host wiring.

## [1.0.0]

Initial release of `crustum/ai-interaction` (`Crustum\AiInteraction`).
