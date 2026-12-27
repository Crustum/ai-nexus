# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.1.0]

### Added

- Cited sources on agent responses: `sources` projection on messages, `source-url`
  stream parts, and Unicode-safe URL validation that preserves the SDK's exact URL.
- Completion reasons: `finish_reason` persisted on assistant messages, projected
  on the thread, and carried on the wire `finish` frame.
- Step inspector: `step_details` projection (per-step model time, usage, linked
  tool executions) backed by the additive nullable `step_observations` column.
- Tool approvals: approval-gated tools pause the turn; the playground tool card
  approves or denies each pending call and the turn resumes streaming from the
  paused message (`POST /chat/{agent}/messages/{message}/approvals`), backed by
  the additive approval-state migration.
- Worker-runtime support: `AiNexus::streams()` accounts for Stimulus workers via
  the `streamsUnder()` capability rule, and chat turns stream through the worker
  chunk producers instead of arriving buffered. Recording stays per-request: a
  regression test pins that sequential turns never share recorder state.
- Runtime qualification harness (`tests/Runtime`): deterministic agents, tool,
  routes, and `check.py` for repeatable real-HTTP streaming verification.
- Error cards offer Retry: resends the failed user message with its attachments
  re-downloaded, as a new message. Switching agents or conversations cancels a
  retry that is still loading its attachments instead of sending it into the
  wrong thread.
- A throwing tool no longer aborts the turn when the SDK returns a failed result
  to the model: the failed execution is retained on the tool card, and repeated
  identical failed calls keep their own execution rows.

### Changed

- `crustum/cakephp-ai` requirement is now `^2.5`, and `cakephp/migrations` is
  accepted at `^4.0|^5.0`. Existing installs upgrade in place through the
  additive Phinx migrations.
- `ai_nexus clear` wipes conversation history, tool rows, and stored
  attachments with raw SQL straight on the storage connection, so it also runs
  on a half-migrated schema where entity mappings no longer match the database.

### Fixed

- The dashboard streaming flag and the wire agree under workers; unknown worker
  adapters stay buffered instead of claiming live updates.
- Unfinished streamed answers are preserved in replay history instead of
  vanishing on reload, and tool results completed before a provider failover
  are captured instead of lost.
- Recorded turns with cited sources no longer fail on `cakephp-ai` 2.5 immutable
  citations, and an immediately failing provider no longer leaves an empty
  assistant row ahead of the error row.
- The dashboard shell and theme tolerate unavailable or blocked `localStorage`
  instead of throwing on load.

## [1.0.0]

Initial release of `crustum/ai-nexus` (`Crustum\AiNexus`).
