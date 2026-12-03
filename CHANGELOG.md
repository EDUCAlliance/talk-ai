# Changelog

All notable changes to Talk AI (`educai`) are documented in this file. The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). See [docs/RELEASING.md](docs/RELEASING.md) for how entries reach the Nextcloud App Store.

## [Unreleased]

## 3.1.1 – 2026-12-03

Fixes the update from 3.0.2 through the Apps page or `occ app:update`. No database change.

### Fixed

- Updating from 3.0.2 to 3.1.0 through the Apps page or `occ app:update` stopped with "Call to undefined method OCA\EducAI\Service\BrandingService::adoptDisplayNameForCustomMenu()" and left Nextcloud in maintenance mode, asking for an upgrade. The step that passes the display name on to Custom menu used a method of the new version while the update still ran with the classes of the old one. It no longer depends on them, and a failure there no longer stops an update. An instance that is stuck after such an update finishes it with `occ upgrade`.

## 3.1.0 – 2026-12-03

Bots for several teams can be approved, bots read long documents to the end and answer only what people write, and the app menu follows the branding and the groups the app is limited to. The upgrade adds one database migration, a column for approvals that are still collected. Reload open Talk AI pages once after the upgrade.

### Added

- A bot can read a file that was put into the chat from start to end. Until now it could only search uploaded files, so "improve this file" or "summarise the whole document" made it search again and again until the request was stopped. The capability "Read documents in chat" now includes the tool `room_read_document` next to the search: every bot with that capability has it from its next message, nothing has to be switched on. It reads the text that was indexed for the search.
- Administrators of models with a large context window can raise how much text one request may read: `occ config:app:set educai agent_read_budget_chars --value=120000` (12,000 to 480,000 characters, default 48,000).

### Changed

- Wiki pages are read in pieces of up to 16,000 characters instead of 3,000. One request reads up to 48,000 characters of wiki pages and uploaded documents. That is as much as twelve steps could deliver before, but it now takes three, which leaves steps for the answer. When that amount is used up, the bot answers with what it has read and names the page or document and the position to continue from. A passage the model asks for twice in one request is sent once.
- The last of the twelve steps of a request is kept for the answer. A request that needs more steps now ends with an answer that says what is done and what is missing, followed by a note that the step limit was reached. The note and the answer are part of the conversation, so "continue" picks up from there. The same answer step follows when a request reaches its 24 tool calls or repeats a tool call without progress; the tool calls of that step are not executed.
- A bot for several groups or teams is approved part by part: one admin of each group or team approves for it, and the bot goes live when all of them have. Groups or teams the submitter manages count as approved when the bot is submitted. Any reviewer can still reject the submission. A changed submission is reviewed again by all, also when only its knowledge sources changed.
- Nextcloud administrators can review team bots, like group bots before, and decide for all teams at once.
- "To review" lists a bot for everybody who manages one of its groups or teams, with the progress. The counter in the navigation counts what still waits for a decision of this user.
- API: bots carry `scope_approvals`, a list of `{id, by, at}` for the groups or teams that approved the waiting version (with `by_name` in the own bot list and in `/approvals`). `/approvals` adds `reviewable_scope_ids`, the groups or teams the reviewer decides for. `POST /api/v1/bots/{id}/approve` can answer with `approval_status: "pending"` when other groups or teams are still asked.

### Fixed

- Bots no longer answer the events of a conversation. Talk reports to a bot when somebody sets the description, renames the conversation, adds or removes a participant, changes a setting, edits or deletes a message or starts a call. Talk AI took each of these as a message from that person, except for a new thread: a bot that answers every message replied to "set the description", and a bot that answers its mention replied when a conversation was renamed to a name with that mention in it. A new poll and a shared location were answered the same way. Now only written messages and shared files reach a bot.
- A request that ran out of steps no longer answers "Sorry, I'm having trouble connecting to the AI service right now". If no answer could be written at all, the bot says that the request needed more steps than one request allows, or that it took too long. The connection message is left for a provider that really cannot be reached.
- Documents uploaded from now on record where each indexed piece starts, so a document is read back exactly as it was converted. Documents indexed before are put together from the overlap of their pieces.
- Talk AI no longer appears in the app menu of users outside the groups it is limited to. Since Nextcloud 34 an app that is limited to groups starts for every user, and Talk AI added its menu entry without checking access. Those users saw the entry, with a broken icon when a custom icon is uploaded, and got "App is not enabled" when they opened it.
- The app menu shows the display name and icon of the branding on Nextcloud 35 as well, also in the desktop and mobile clients. Nextcloud 35 replaced them with the name and icon from the app's package metadata.
- Custom menu (`side_menu`) shows the display name of the branding. `educai:branding:set` and `reset` now also write the app setting Custom menu reads, and the upgrade copies a name that was set before.
- A bot for several teams could wait for approval forever. Only somebody who managed every one of its teams could review it, and Nextcloud administrators could not review team bots at all, so with no such person the bot was in nobody's "To review". The same was true for a team that was added to an approved bot.
- A waiting change that makes a bot personal could be decided by nobody. Making a bot personal now takes effect at once, also while another change waits.
- An approval could land on a bot that its owner changed at the same moment. Decisions about one bot now run one after the other, each on the bot as it is then.
- The review named "the admins of the teams" as reviewers although none of them could decide alone. It now says who really reviews, and the bot page of the owner shows which groups or teams have approved and which are still asked.

## 3.0.2 – 2026-11-11

Two fixes for document conversion with Docling. No database change.

### Added

- OpenDocument texts, spreadsheets and presentations (ODT, ODS, ODP) are converted when the Docling Serve profile is selected, as knowledge sources and as attachments in Talk. Until now Talk AI listed them as unsupported files and never sent them. Docling reads them without OCR or a vision model. The AcademicCloud / EDUC profile is unchanged.

### Fixed

- Long documents no longer fail with "Docling conversion timed out" after two minutes. Talk AI now waits up to 10 minutes for one conversion (one more minute per megabyte above two, at most 15) instead of 2 to 10. The old limit followed the file size, so a small PDF with many pages was given up while the server was still working on it, and the files sent after it had to wait behind it. Docling Serve's own limit `max_sync_wait` has a default of 120 seconds and must be raised on the server as well; see [docs/DOCLING.md](docs/DOCLING.md).

## 3.0.1 – 2026-11-11

No change to the app itself. This release only renews a screenshot on the Nextcloud App Store.

### Fixed

- The App Store showed an outdated picture of the admin settings: its image cache keeps the first picture it stored for an address, so the screenshot got a new file name.

## 3.0.0 – 2026-11-11

**Requires Nextcloud 32–35.** Talk AI gets a new app page: finding, creating, editing and reviewing bots moved there from the personal settings. The upgrade adds one database migration, the guest switch of a bot. Bots that are shared with everyone keep answering guests, and no other bot starts to. Reload open Talk AI pages once after the upgrade.

### Added

- The app page is the one place for bots, with its own navigation: Discover, My bots, To review (for people with approval rights), Activity and a short guide. Every view has a link of its own.
- New bot: a template and five steps (basics, who uses it, knowledge, capabilities, check and finish) with a preview in a sidebar. Sources chosen on the way are attached when the bot is created. A bot that needs approval can be created and submitted in one go.
- Bot page with an overview, the history of creation and approval, and the settings in tabs. A save bar collects the changes and says when they go into review first.
- Reviews show what a change to an approved bot alters, the reason, the instruction and the knowledge sources. Feedback is written next to the decision.
- Bots show who can use them by one colour per audience, always together with an icon and the words. The colours are the four of the EDUC logo: violet for only you, green for a group, orange for a team and pink for everyone. Group and team admins get "Edit" on bots of their audience.
- A tour behind "How Talk AI works": it walks through the real pages, highlights one element per step and explains it, in the words for what this user has (no step for "To review" without approval rights). Enter and the arrow keys move, Escape ends it; on small screens the explanation sits at the bottom. The short guide stays reachable from the tour.
- Preview chat while creating a bot: the sidebar answers a few messages with the instruction and the model of the form, before the bot exists. Nothing is stored. Knowledge and capabilities work once the bot is created, and the real conversation happens in Talk.
- Docling Serve: administrators choose how documents are read: the unchanged request, the standard pipeline, or the vision model of a preset that is configured on the Docling server (`pipeline=vlm` with `vlm_pipeline_preset`). Model, address and key stay on the Docling server. Connection test and detection use the same choice, a result for one choice does not count for another, and a refused preset is reported without converting the document another way.
- Personal assistant: Discover and My bots invite every user to set up one bot of their own, whatever other personal bots they have. Once it exists, the invitation disappears and the assistant is pinned in first place. It is an ordinary personal bot with a mention name of its own (`@assistant-<user>`); its folders are added on its page.
- Guests: every bot has the switch "Also answer guests", on its page under "Advanced" and under "Advanced" in the last step of "New bot". Guests are people who take part in a public conversation without being signed in. The switch is independent of the audience and opens nothing for signed-in users. For a shared bot it is reviewed like every other change, and the review, the overview and the bot details name the guests next to the audience.

### Changed

- The personal settings point to the app page. Creating, editing and reviewing bots, and the activity, moved there.
- Capabilities are switches named after what they do (documents in chat, images, voice messages); the exact tool list stays under "Advanced". The knowledge search turns on with the first source and can be paused there.
- Submitting a bot for approval asks one question instead of four.
- A bot answers guests only when its guest switch is on. Until now exactly the bots that are shared with everyone did; the upgrade turns the switch on for them, so they keep answering. A new bot for everyone starts with the switch off.
- Guests use a bot in conversations where a signed-in person has activated it. They can no longer activate a bot, answer its activation questions or reset it with `((RESET))`.
- A request that waited in the queue is not answered when its sender has lost access to the bot in the meantime, for example because the guest switch was turned off.
- Knowledge sources follow the same rule as saving: administrators can no longer add or remove sources of other people's personal bots, which they could never save. They can still read them.
- API: `GET /api/v1/bots`, `/public-bots` and `/approvals` return additional fields (`can_edit`, `tools`, source counts, `live_tools`, `is_assistant`). Whoever may save a bot may now also load it, its tools and its sources. `POST /api/v1/bots` accepts `assistant: true` to create the personal assistant of the user and answers 409 (`assistant_exists`) when there already is one. `POST /api/v1/bots/preview` answers a short conversation with the instruction and model of a draft. The settings carry `docling_pipeline` and `docling_vlm_preset`; they are stored as app configuration, without a database migration. Bots carry `allow_guests`; `POST` and `PUT /api/v1/bots` accept `allowGuests` (left out means unchanged), and the review target of `/approvals` contains it.

### Security

- Hardening: only senders that are accounts of this instance (`users/…`) are matched against the owner, the tester and the reviewers of a bot. Before, the part after the last slash of any Talk sender name was compared, so a sender of another kind (a guest invited by e-mail, a user of another server) whose name equals a user id would have been taken for that user.

## 2.45.0 – 2026-11-02

**Requires Nextcloud 32–35.** Installations on Nextcloud 30 or 31 stay on 2.43.2. The upgrade adds two database migrations (course link settings and the API connection tables); nothing is approved, assigned or reindexed by it.

### Added

- OpenAPI connections: administrators import an OpenAPI 3.0 document and offer individually reviewed, read-only operations as bot tools (Administration → Talk AI → Capabilities → API connections). An import only creates a draft, every operation needs an explicit read-only confirmation, approving and enabling are separate steps, and every call is checked again before a request is sent.
- EDUC course catalogue preset, usable as the record source of the catalogue tools with an explicit switch and rollback.
- Course link template and accepted origins with a live preview. Answers only contain verified course links.
- Index maintenance names each failed knowledge source with its bot, owner and cause, and shows administrators the technical detail with credentials masked.

### Changed

- Frontend migrated to Vue 3 and Nextcloud Vue 9.
- While a tool runs, Talk shows its label instead of the internal tool name.

### Removed

- Support for Nextcloud 30 and 31.

### Security

- HTTP responses are no longer decoded automatically (mitigation for CVE-2026-111497). Talk AI requests uncompressed responses and refuses compressed ones, so LLM providers and proxies must honour `Accept-Encoding: identity`.
- Updated vulnerable frontend dependencies (DOMPurify 3.4.17, Axios 1.21.0, Vite 7.3.7 and others) and hardened admin icon preview URLs.

## 2.43.2 – 2026-10-26

### Fixed

- The Talk webhook URL is generated independently of the route cache, so activating the app no longer registers the instance homepage instead of the webhook endpoint. Invalid or homepage webhook URLs are rejected before registration.
- The upgrade repairs recognised, managed registrations affected by this bug and keeps the bot ID, webhook secret, room assignments and enabled state.

## 2.43.1 – 2026-10-25

Keep Nextcloud background jobs running: older folder indexes without per-file identities are withheld until an automatic refresh completes.

### Changed

- File and folder knowledge refreshes automatically after changes made through Nextcloud.
- Indexing resumes after embedding-provider quota pauses without losing completed batches. The last complete index is kept on temporary failures, and replacement indexes are published atomically.
- Knowledge search returns clearly labelled lower-confidence candidates when no result meets the preferred similarity threshold.
- Wiki and Collectives tools handle page creation, conflicts, subpage hierarchy, links and paginated listings more reliably and verify their writes.
- Model tests distinguish access, quota, timeout, invalid-response and empty-answer failures. Improved GPT-6 parameter compatibility.

### Fixed

- Inaccessible files are excluded immediately after a share is revoked, including shared children of an otherwise accessible folder.
- Room attachment indexes are repaired on retry and after model or chunk-setting changes.
- Room creation with session cookies on port-based URLs. Bots are no longer activated from email addresses, URLs or paths.
- Cancelling bot forms, onboarding and sharing dialogs. Wiki selections survive delayed, out-of-order or failed requests.

## 2.43.0 – 2026-10-14

Review the new response ceiling for your models and set lower per-model overrides where needed.

### Added

- Redesigned administration with Overview, Models, Knowledge, Capabilities, System and Bots tabs, a setup checklist and a save/discard bar.
- Explicit connection checks for model responses, document conversion, image understanding, speech to text and the course catalogue.
- Configurable response length: a 32,768-token budget per model response with optional per-model overrides.
- Assisted Docling setup with "Detect and test".

### Changed

- Primary and secondary model lists refresh independently and keep the last successful list on failure. Administrators search and approve models and can add unlisted IDs.
- Model selections stay bound to their provider. "Use administrator default" restores real inheritance.
- Replies that reach the provider's output limit are delivered with a notice instead of a generic failure.
- Provider addresses ending in `/v1` work directly for chat and image understanding.
- Improved contrast in light and dark themes.

## 2.42.2 – 2026-10-07

### Added

- Nextcloud 35 support (Nextcloud 30–35).
- Docling Serve API support with API profile and authentication settings, and "Test PDF conversion".
- Complete German translation of the administration and bot settings.

### Changed

- Talk webhook requests are limited to 1 MiB and rejected early when their signature or payload is invalid.
- When a request exceeds the model's context window, the bot explains this in Talk. Replies longer than Talk's message limit are split into several messages.

### Fixed

- Fresh installations failed with `Column "oc_educai_wiki_roots"."active" is type Bool and also NotNull`.
- Reading a wiki page from an offset returns the correct section, and upgraded installations no longer report a schema mismatch for the wiki tables.

## 2.41.0 – 2026-09-16

### Added

- Optional course catalogue integration and installation branding in the public `educai` package. The catalogue is disabled by default on new installations.
- Index maintenance in the administration.

### Changed

- Catalogue indexing keeps the previous records when a fetch is incomplete or an embedding batch fails.

## 2.40.0 – 2026-08-28

### Added

- Localized frontend and API responses.

### Changed

- Reworked agent execution and hardened queued delivery.

### Fixed

- Requests are retried when a provider rejects `temperature` or `max_tokens`, including fallback models with reasoning parameters.
- Empty user or assistant turns, orphaned tool results and empty tool property arrays are no longer sent, and provider 4xx errors are no longer silent.

## 2.39.5 – 2026-07-21

### Changed

- Compact EU co-funding logo in the App Store description.

## 2.39.4 – 2026-07-21

### Added

- "Co-funded by the European Union" logo and funding disclaimer in the App Store description.

## 2.39.3 – 2026-07-19

### Fixed

- Requests to reasoning models.

## 2.39.2 – 2026-07-14

### Changed

- Contact address changed to nextcloud.apps@educalliance.eu.

## 2.39.1 – 2026-07-13

First public release on the Nextcloud App Store: multiple purpose-built AI bots in Nextcloud Talk, each with its own prompt, model, knowledge and tools; personal, group, team and global visibility with an approval workflow; any OpenAI-compatible endpoint; knowledge sources with optional Docling conversion; document search, image analysis, audio transcription, Markdown wikis and MCP tools; and native Talk integration with Smart Picker support.
