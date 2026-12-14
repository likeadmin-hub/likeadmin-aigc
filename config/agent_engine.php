<?php
// Explicit tenant IDs only. Empty lists keep legacy behavior for new requests.
return [
    'pilot'=>env('agent_engine.pilot_tenants',''),
    'observe'=>env('agent_engine.observe_tenants',''),
];
