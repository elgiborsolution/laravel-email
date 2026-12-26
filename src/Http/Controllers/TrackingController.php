<?php

namespace ESolution\LaravelEmail\Http\Controllers;

use ESolution\LaravelEmail\Models\BroadcastRecipient;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class TrackingController extends Controller
{
    /**
     * Open-tracking pixel: records the first open for the recipient token.
     *
     * Public (linked from sent emails), token-protected. Always returns a 1x1 GIF.
     */
    #[OpenApiResponse(200, '1x1 transparent GIF.', mediaType: 'image/gif', type: 'string', format: 'binary')]
    public function pixel($token)
    {
        $id = BroadcastRecipient::idForToken($token);
        if ($id) {
            DB::table('le_broadcast_recipients')->where('id', $id)->whereNull('opened_at')->update(['opened_at' => now()]);
        }
        $gif = base64_decode('R0lGODlhAQABAPAAAAAAAAAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==');
        return new Response($gif, 200, ['Content-Type' => 'image/gif', 'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0']);
    }

    /**
     * Unsubscribe confirmation page (HTML form that POSTs to the same URL).
     *
     * GET only confirms: link scanners/prefetchers must not unsubscribe people.
     */
    #[OpenApiResponse(200, 'HTML confirmation page.', mediaType: 'text/html', type: 'string')]
    public function confirmUnsubscribe($token)
    {
        $action = e(route('laravel_email.unsubscribe', ['token' => $token]));
        $html = '<!doctype html><html><head><meta charset="utf-8"><meta name="robots" content="noindex">'
            .'<title>Unsubscribe</title></head><body>'
            .'<form method="post" action="'.$action.'">'
            .'<input type="hidden" name="List-Unsubscribe" value="One-Click">'
            .'<p>Do you want to stop receiving these emails?</p>'
            .'<button type="submit">Unsubscribe</button></form></body></html>';

        return response($html, 200)->header('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * Unsubscribe the recipient token and add the address to the suppression list.
     *
     * Target of the confirm form and of RFC 8058 one-click `List-Unsubscribe-Post`. Unknown tokens also get 200.
     */
    #[OpenApiResponse(200, 'Plain-text confirmation.', mediaType: 'text/plain', type: 'string')]
    public function unsubscribe($token)
    {
        $row = DB::table('le_broadcast_recipients')->select('id','email')->where('id', BroadcastRecipient::idForToken($token))->first();
        if ($row) {
            DB::table('le_broadcast_recipients')->where('id',$row->id)->update(['unsubscribed_at' => now()]);
            DB::table('le_suppressions')->updateOrInsert(['email'=>strtolower($row->email)], ['reason'=>'unsubscribe','updated_at'=>now(),'created_at'=>now()]);
        }
        return response('You have been unsubscribed.', 200)->header('Content-Type', 'text/plain');
    }
}
