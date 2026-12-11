PptPrompts::COMPOSITION incorporates four original bullets from SMART_VISUAL_EVIDENCE_PROMPT and SMART_OVERFLOW_PREVENTION_PROMPT. Presenton, Apache License 2.0, commit `d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4`. The surrounding native structured-output instructions are specific to this application. [Original source](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/utils/llm_calls/generate_smart_presentation.py)

`smart-system.txt` and `smart-html.txt` preserve the evaluated upstream Smart system and HTML-format strings verbatim. The PHP message constructor, delimiter parsing, continuation and layout checks port the corresponding source to the application's runtime. Marketplace assets are an optional addition passed through user instructions.

- [Smart generation and validation](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/utils/llm_calls/generate_smart_presentation.py)
- [Smart geometry checks](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/utils/smart_slide_layout.py)

`smart-agent.txt` preserves the upstream Smart assistant's instructions. `smart-agent-tools.json` maps its tool descriptions, aliases, and schema constraints to the marketplace function format. The application applies its existing per-tenant page limit and defers opted-in image generation to its image queue.

- [Smart assistant instructions](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/services/chat/prompts.py#L169)
- [Smart tool definitions](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/services/chat/tools.py#L386)
- [Upstream input models](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/services/chat/schemas.py)

`PptStandardPrompts.php` adapts Presenton's Standard outline, presentation structure, and slide content prompts at the same Apache-2.0 revision. It preserves audience-facing outlines, template layout selection by zero-based index, and per-layout content generation. It adapts the response fields to LikeAdmin's native outline and slide format and requires supplied evidence for charts and tables.

- [Standard outline prompt](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/utils/llm_calls/generate_presentation_outlines.py)
- [Standard structure prompt](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/utils/llm_calls/generate_presentation_structure.py)
- [Standard slide content prompt](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/utils/llm_calls/generate_slide_content.py)

`standard-layout-profiles.json` records twelve adaptations of Presenton Template V2 layouts from this revision. Every profile identifies the original template, layout, and components. Slot roles and compositions are mapped to LikeAdmin's editable slide grid and export rather than bundling the complete Template V2 renderer or the source artwork. The structure call selects these profiles before page content is produced. An image slot schedules an owned marketplace asset with the existing queue and billing.

- [Template sources](https://github.com/presenton/presenton/tree/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/templates)
- [Standard page and asset scheduling](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/api/v1/ppt/endpoints/presentation.py#L2364)
