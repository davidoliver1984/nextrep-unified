<?php

use App\Mcp\Servers\NextRepServer;
use Laravel\Mcp\Facades\Mcp;

Mcp::web('/mcp/nextrep', NextRepServer::class)
    ->middleware('auth:sanctum');
