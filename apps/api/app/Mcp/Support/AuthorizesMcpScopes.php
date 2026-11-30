<?php

namespace App\Mcp\Support;

use Laravel\Mcp\Request;

trait AuthorizesMcpScopes
{
    private function canUseScope(Request $request, string $scope): bool
    {
        $user = $request->user();

        return $user !== null
            && method_exists($user, 'tokenCan')
            && $user->tokenCan($scope);
    }
}
