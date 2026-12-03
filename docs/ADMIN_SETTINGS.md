# Administrator settings

**Administration settings → Talk AI** is organised in six tabs. Every tab can be opened directly with `?tab=<name>`, for example `/settings/admin/educai?tab=knowledge`.

| Tab | Contents | Saving |
| --- | --- | --- |
| Overview | Items that need attention and one status card per area. A new installation sees a four-step setup checklist instead. | – |
| Models | Primary and secondary provider, default and fallback model, models released for bots, creativity, response length, conversation memory, exceptions per model, test request | Save bar |
| Knowledge | Knowledge sources (RAG), embeddings, index maintenance, document conversion (Docling), course catalogue | Save bar |
| Capabilities | Image understanding, speech to text, MCP tools | Save bar; MCP tools apply immediately |
| System | Talk connection (webhook secret and URL), rate limits and queue, time limits, app icon | Save bar |
| Bots | All bots with status filter and search | Applies immediately |

## Saving

A bar at the bottom appears as soon as a value differs from the saved state. It names the changed areas and offers **Save** and **Discard**, and tabs with unsaved changes carry a dot. The browser asks before leaving the page with unsaved changes. Bots, MCP tools, icon uploads, reindexing and queue processing are not part of the form and take effect immediately.

The saved payload is the same as before the redesign. The only addition is an optional `clearCredentials` list for removing keys explicitly (see below).

## Keys

Stored keys are never sent back to the browser. A stored key is shown as **Stored** with **Replace**, and optional keys also offer **Remove**. Leaving a field empty always keeps the stored key. A key is removed only when **Remove** was chosen and the settings are saved. The primary API key and the webhook secret can only be replaced.

Embeddings, image understanding and speech to text either use the primary provider (no own endpoint or key) or an own endpoint. Switching back to the primary provider clears the own endpoint and removes the separate key on save.

## Overview and checks

The overview is based on saved settings only. Unsaved edits do not change it.

Explicit tests of the model, Docling, image understanding, speech to text and the course catalogue are remembered on the server. The overview shows the last result together with whether it still matches the saved configuration. A test of unsaved values counts once exactly those values are saved. Only the success flag, time, duration, a short summary and the safe error text are stored, plus an HMAC of the tested configuration keyed with the instance secret. Keys and provider responses are never stored.

## Course links

The course catalogue section configures which web address bots use for a course: a link field in the record on accepted origins, otherwise a template with the record ID. Without configuration bots say that the course link is not available. See [course links from the catalogue](CATALOGUE_LINKS.md).

## Document conversion

Enter the server address and, if the server requires it, a key. **Detect and test** looks for the Docling Serve or the AcademicCloud/EDUC-compatible API, chooses the authentication and proves the result with one small PDF conversion. Docling Serve wins if a server offers both. A successful detection fills in profile and authentication as unsaved changes; a failed one leaves the form unchanged. Both can still be set manually. See [Docling setup](DOCLING.md) for the detection steps.

## Reading budget of a request

A bot reads wiki pages and uploaded documents in pages of up to 16,000 characters, and up to 48,000 characters in one request. The default fits models with a context window of about 32,000 tokens. There is no field for it in the settings; administrators of models with a larger context window raise it on the command line:

```bash
sudo -u www-data php occ config:app:set educai agent_read_budget_chars --value=120000
```

Values from 12,000 to 480,000 are used, and one read may use a third of the budget. `occ config:app:delete educai agent_read_budget_chars` returns to the default. See [reading wiki pages and uploaded documents](webhook-limits.md#reading-wiki-pages-and-uploaded-documents) for how the budget relates to the context window.

## Released models

With **Bots may choose a released model themselves** switched on, models are released per provider in a checklist with a filter. Released models are listed first. The list marks the default and fallback model, newly listed models (first listed within the last 14 days) and released models that the provider's current model list does not contain (**Not listed**). Newly listed models are never released automatically. Models the provider does not list can be added with their provider and model ID.
