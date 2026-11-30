# Talk webhook size limits

Talk AI accepts a maximum **1 MiB (1,048,576 bytes)** per incoming webhook body.
The limit is enforced on the actual stream, including when Content-Length is
absent or inaccurate, and before Talk AI verifies the signature or decodes JSON.
An oversized body returns HTTP 413. Missing/invalid authentication returns HTTP
401; malformed JSON and invalid payload shapes return HTTP 400. Operational
failures after acceptance retain the existing HTTP 200 acknowledgement to avoid
re-running the bot/provider because of webhook retries.

This is a transport limit, **not** the configured LLM conversation token budget.
Talk ordinarily sends the current message and, for a reply, one quoted parent;
it does not include the entire accumulated chat history. Talk permits up to
32,000 Unicode characters per message. The 1 MiB envelope accommodates two
maximum-size emoji messages with both JSON-encoding layers and ordinary metadata.

The application limit cannot bound memory already used by Nextcloud, another
installed app, or a reverse proxy before the controller runs. For a pre-PHP
boundary, configure the web server or reverse proxy to enforce the same limit
specifically on `/apps/educai/webhook/talk` (and the equivalent `index.php` URL).
Do not apply this small limit globally to Nextcloud file uploads.

## Model context is a separate limit

Talk AI loads up to 50 stored conversation messages and estimates their tokens as
one token per four Unicode characters. The configured conversation-context budget
selects history; it deliberately retains the newest user message even when that
message alone exceeds the budget. System prompts, tool schemas and agent-loop
observations add further context. Consequently this setting does **not** guarantee
that a request fits a model's actual context window.

An explicit provider context-limit error now stops the request without retrying
the same input through parameter-compatibility or fallback paths. The user receives
a specific suggestion to shorten the request, reduce history or use a larger-context
model. Completed tools are not replayed, and the error is not stored as assistant
history. There is no automatic summarization or silent truncation of the current
user message; exact model-aware token budgeting remains a separate feature.

## Long replies

Replies over 32,000 Unicode characters are sent as multiple individually signed
Talk messages. Short replies keep their existing delivery path. Chunk references
are stable across retries of the same queued delivery, but Talk itself does not
deduplicate references. Talk AI checks committed comments by room, bot identity,
reference and content before resending a chunk. It stops after an unconfirmed
transport timeout instead of blindly duplicating a possibly accepted chunk; the
trace records partial/unconfirmed delivery.

This is not an atomic exactly-once delivery protocol. Talk also trims each message
and rejects whitespace-only messages, so chunk-edge whitespace and Markdown
formatting spanning messages are not guaranteed to render identically to one
unlimited message. Non-whitespace text is not intentionally dropped.

## Steps of one request

One request runs at most 12 model turns and 24 tool calls. The last turn is kept
for the answer. Three things tell the model so, because none of them is enough
for every model and provider:

- The system prompt gets a section that asks for an answer in plain text with
  what has been gathered, for what is still missing and, after reading a document
  or wiki page, for its name and the `next_offset` to continue from.
- The newest tool result ends with a note that no further tool call is possible
  and that a tool call would be discarded. Only the request carries the note; the
  activity shows it in the request of that turn.
- The request is sent with `tool_choice: "none"`. A provider that rejects the
  request (HTTP 400, 422 or 501) gets the same turn once more without it.

No turn follows the twelfth.

The answer turn also comes earlier: when a turn would exceed the 24 tool calls of
a request, or repeats a tool call without progress, none of the calls of that turn
is executed. Each of them gets a result that says so (`tool_call_limit_reached`
or `repeated_tool_call`), and the next turn is the answer turn. A model that calls
many tools at once therefore ends with an answer as well.

- An answer written on that turn is delivered and followed by **Response possibly
  incomplete: step limit for one request reached. Ask me to continue if something
  is missing.** Text and notice are stored in the conversation history, so the next
  message can continue from them. The activity run is **Incomplete**.
- If the model calls a tool on that turn anyway or returns nothing, nothing is
  executed and the user reads that the request needed more steps than one request
  allows.
- A request that runs into its time limit says that it took too long. Only a
  provider that cannot be reached or fails is reported as an unavailable AI
  service, on the last turn like on any other.

A run with a single allowed turn, or without tools, behaves as before.

## Reading wiki pages and uploaded documents

`wiki_read_page` and `room_read_document` return a document in pages. The
serialized result of one read, JSON escaping and metadata included, may be up to
16,000 Unicode characters long. All reads of one request together may be up to
48,000 characters long: the read budget. That is the amount twelve turns of the
general 4,000-character limit could deliver before, so a whole request does not
grow, but a document of that size takes three reads instead of twelve and leaves
turns for the answer.

The agent passes the characters a read may still use as `limit` and shortens an
oversized result **before** encoding. `returned_length`, `next_offset` and
`has_more` always match the delivered text, also for quote-, backslash- or
control-heavy files. Metadata that leaves no room for progress returns a tool
error rather than an unchanged pagination cursor.

A passage that was already returned in the same request is not sent again: the
read returns no content, `already_returned` names the range and `next_offset`
points behind it. A model that asks for the same page several times in one turn
would otherwise use up the budget with that one page. After a tool call that is
not read-only, for example a wiki write, and for a document whose length has
changed, the passage is returned again.

When less than 1,000 characters of the budget are left, a further read is not
executed. The model receives the error `read_budget_exhausted` with the requested
offset and the instruction to answer now and to tell the user where to continue.

All other tools keep the limit of 4,000 characters per result and do not use the
read budget.

Administrators of models with a large context window can raise the budget:

```bash
sudo -u www-data php occ config:app:set educai agent_read_budget_chars --value=120000
```

Values from 12,000 to 480,000 are used, anything else falls back to 48,000. One
read may always use a third of the budget. As a rule of thumb, four characters of
prose and three characters of code or markup are one token, and the read text
needs room in the context window next to the conversation memory, the tool
descriptions and the answer.
