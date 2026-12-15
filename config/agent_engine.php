<?php
// Explicit tenant IDs only. Empty lists keep legacy behavior for new requests.
return [
    'pilot'=>env('agent_engine.pilot_tenants',''),
    'observe'=>env('agent_engine.observe_tenants',''),
    // Existing pilot tenants, PC only. Empty disables native decisions for new turns.
    'native_protocols'=>env('agent_engine.native_protocols','openai_chat openai_responses anthropic_messages'),
    // New pilot turns only. 11 restores the previous native/JSON paths.
    'decision_version'=>env('agent_engine.decision_version',12),
];
