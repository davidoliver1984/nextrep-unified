<?php

use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Command\Command;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('nextrep:issue-chatgpt-token {email} {--read-only}', function () {
    $user = User::query()->where('email', $this->argument('email'))->first();

    if ($user === null) {
        $this->error('No NextRep user has that email address.');

        return Command::FAILURE;
    }

    $abilities = $this->option('read-only')
        ? ['mcp:read']
        : ['mcp:read', 'mcp:write'];

    $token = $user->createToken(
        'chatgpt-sites',
        $abilities,
        now()->addDays(90),
    );

    $this->warn('Copy this token now. It will not be shown again:');
    $this->line($token->plainTextToken);

    return Command::SUCCESS;
})->purpose('Issue a 90-day scoped token for the private NextRep ChatGPT plugin');
