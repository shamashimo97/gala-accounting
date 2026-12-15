<?php

namespace App\Mcp;

use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Http\Request;

/** The context of one tool call: who is calling, with which token, from where. */
final class Call
{
    public function __construct(
        public readonly ApiToken $token,
        public readonly User $user,
        public readonly ?Request $request = null,
        public readonly bool $preview = false,
    ) {}

    public function asPreview(): self
    {
        return new self($this->token, $this->user, $this->request, true);
    }
}
