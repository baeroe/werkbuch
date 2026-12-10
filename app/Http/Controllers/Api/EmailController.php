<?php

namespace App\Http\Controllers\Api;

use App\Actions\Account\RequestEmailChange;
use App\Http\Api\Body;
use App\Http\Controllers\Controller;
use App\OpenApi\AccountSchemas;
use App\Support\Actor;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The own address (only from the session, EnsureSession).
 */
final class EmailController extends Controller
{
    /**
     * Ask to change the own address (session only).
     *
     * A mail with a link valid for an hour goes to the new address; the address changes only when the link is opened
     * in a session of the account. The answer is the same when the address belongs to another account (no mail goes
     * out then). Without a mail server: 409 `mail_not_configured`, an org admin changes the address.
     */
    #[Body(AccountSchemas::class, 'email')]
    public function store(Request $request): Response
    {
        RequestEmailChange::run(Actor::fromRequest($request), $request->all());

        return response()->noContent();
    }
}
