PptPrompts::COMPOSITION incorporates four original bullets from SMART_VISUAL_EVIDENCE_PROMPT and SMART_OVERFLOW_PREVENTION_PROMPT. Presenton, Apache License 2.0, commit `d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4`. The surrounding native structured-output instructions are specific to this application. [Original source](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/utils/llm_calls/generate_smart_presentation.py)

`smart-system.txt` and `smart-html.txt` preserve the evaluated upstream Smart system and HTML-format strings verbatim. The PHP message constructor, delimiter parsing, continuation and layout checks port the corresponding source to the application's runtime. Marketplace assets are an optional addition passed through user instructions.

- [Smart generation and validation](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/utils/llm_calls/generate_smart_presentation.py)
- [Smart geometry checks](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/utils/smart_slide_layout.py)

`smart-agent.txt` preserves the upstream Smart assistant's instructions. `smart-agent-tools.json` maps its tool descriptions, aliases, and schema constraints to the marketplace function format. The application applies its existing per-tenant page limit and defers opted-in image generation to its image queue.

- [Smart assistant instructions](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/services/chat/prompts.py#L169)
- [Smart tool definitions](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/services/chat/tools.py#L386)
- [Upstream input models](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/services/chat/schemas.py)

`standard-outline.txt`, `standard-structure.txt` and `standard-slide.txt` are the upstream Standard system prompt texts, with runtime fields mapped to PHP and editable plain text. The outline uses the original Markdown content field, projected into the existing review editor. The catalog planner keeps the selected template index for each reviewed page.

`PptStandardPrompts.php` adapts Presenton's Standard outline, presentation structure, and slide content prompts at the same Apache-2.0 revision. It preserves audience-facing outlines, template layout selection by zero-based index, and per-layout content generation. It adapts the response fields to LikeAdmin's native outline and slide format and requires supplied evidence for charts and tables.

- [Standard outline prompt](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/utils/llm_calls/generate_presentation_outlines.py)
- [Standard structure prompt](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/utils/llm_calls/generate_presentation_structure.py)
- [Standard slide content prompt](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/utils/llm_calls/generate_slide_content.py)

`standard-layout-profiles.json` records adaptations of Presenton Template V2 layouts from this revision. Every profile identifies the original template, layout, and components. Slot roles and compositions map to LikeAdmin's editable slide grid and PowerPoint export. The structure call selects these profiles before page content is produced. The Editorial card row uses two independently editable cards with a distinct marketplace image slot on each.

- [Template sources](https://github.com/presenton/presenton/tree/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/templates)
- [Standard page and asset scheduling](https://github.com/presenton/presenton/blob/d4b7a8026bcb20194d5e6c3d1a1a2e2912e63bd4/servers/fastapi/api/v1/ppt/endpoints/presentation.py#L2364)

### Standard generation messages

The Standard templates and message builders use Presenton [2c232599d](https://github.com/presenton/presenton/tree/2c232599d018644856303585061f749eedb3685d/servers/fastapi/utils), Apache-2.0. The original license is in this directory.

- standard-slide.txt and standard-slide-user.txt come from the two prompt literals in llm_calls/generate_slide_content.py. PptPresentonRequest ports field interpolation and JSON spacing.
- standard-structure.txt uses GET_MESSAGES_SYSTEM_PROMPT from llm_calls/generate_presentation_structure.py. The {sp} markers preserve the upstream spaces at line ends. PptCatalogStructure supplies the final newline.
- standard-outline.txt and standard-outline-user.txt use get_system_prompt and get_user_prompt from llm_calls/generate_presentation_outlines.py. The variable arguments have PHP placeholders. Estimates and implicit presenter names are excluded. The local editor still tracks citations and approved edits.
- standard-feedback.txt uses structured_validation_feedback_user_message from llm_utils.py. PptPresentonRequest retains each user correction and sends the schema once on JSON-object transports. PptStandardSchema uses the native validator for the supported layout fields.

Source-bound pages retain the evidence review, tolerate shorter text and notes, and require exact source values. No external API or Python process is required by the application.
