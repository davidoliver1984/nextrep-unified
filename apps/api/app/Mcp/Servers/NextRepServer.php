<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\AppendFieldNote;
use App\Mcp\Tools\CreateTrainingTemplate;
use App\Mcp\Tools\DeleteTrainingTemplate;
use App\Mcp\Tools\GetCurrentTrainingProgramme;
use App\Mcp\Tools\GetFieldNotes;
use App\Mcp\Tools\SubmitWorkoutSession;
use App\Mcp\Tools\UpdateTrainingTemplate;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('NextRep')]
#[Version('0.1.0')]
#[Instructions('NextRep is the authoritative training record. Read canonical exercise IDs before logging workouts, and preserve the same idempotency key when retrying a submission.')]
class NextRepServer extends Server
{
    protected array $tools = [
        GetCurrentTrainingProgramme::class,
        CreateTrainingTemplate::class,
        UpdateTrainingTemplate::class,
        DeleteTrainingTemplate::class,
        SubmitWorkoutSession::class,
        GetFieldNotes::class,
        AppendFieldNote::class,
    ];
}
