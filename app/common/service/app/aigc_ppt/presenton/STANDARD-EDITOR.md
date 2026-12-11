# Standard editor tool contract

The Standard editor tool names, request fields, and inspect-before-edit workflow
follow Presenton OSS at commit `d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4`, licensed
under Apache 2.0. See the bundled [license](LICENSE).

- [Tool registry](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/services/chat/tools.py)
- [Tool input schemas](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/services/chat/schemas.py)
- [Standard assistant instructions](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/services/chat/prompts.py)

`standard-agent.txt` and `standard-agent-tools.json` adapt the supported subset
to LikeAdmin's native slides. Element paths are derived from the persisted
page fields and scene block or figure IDs. The adapter edits text, lists,
table cells, native bar or line charts, and image positions already represented
by the current layout. It also adds a filled slide from a supported layout,
changes an inspected entire slide with compatible assets, or deletes a specified
slide. A reflow retains its existing compatible pictures, speaker notes, outline
summary, and chart units, sources, and series. A layout that would truncate
supplied block content or remove an existing chart, table, or image is rejected.

A tool write is constrained to the selection or the pages named in the current
request. The selected slide is the default when no page is specified. Insertions
and deletions keep the authorization attached to the original page indices.
An unresolved write error discards that turn's mutations. Image replacement
uses a per-turn pending receipt and queues the existing marketplace job only
after that receipt is assigned to an inspected image position. The previous
asset receipt remains valid until the replacement is ready. The adapter does
not expose unsupported Template V2 component kinds, editing properties or icon
retrieval. Legacy decks keep their existing editor contract.
