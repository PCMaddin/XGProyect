<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fields that hold one value: sent as a list (?mode[]=1) they count as not
 * sent. $request->string() turned the list into an error, so any visitor
 * could fill the error log and the operators' error page.
 */
class SingleValues
{
    private const FIELDS = [
        'alliance', 'ban_name', 'changelog_language', 'email', 'file', 'from', 'inputEmail', 'inputPassword', 'invite', 'item', 'language', 'mode', 'name',
        'page', 'password', 'redirect', 'resource', 'status', 'subject', 'tag', 'technology', 'term', 'text', 'title', 'type',
        'unban_name', 'user', 'username',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $this->clean($request->query);
        $this->clean($request->request);

        $response = $next($request);
        assert($response instanceof Response);

        return $response;
    }

    /**
     * @param InputBag<string> $input
     */
    private function clean(InputBag $input): void
    {
        $all = $input->all();

        foreach (self::FIELDS as $field) {
            if (is_array($all[$field] ?? null)) {
                $input->remove($field);
            }
        }
    }
}
