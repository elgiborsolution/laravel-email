<?php

namespace ESolution\LaravelEmail\Http\Controllers;

use ESolution\LaravelEmail\Models\BroadcastRecipient;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class TrackingController extends Controller
{
    public function pixel($token)
    {
        $id = BroadcastRecipient::idForToken($token);
        if ($id) {
            DB::table('le_broadcast_recipients')->where('id', $id)->whereNull('opened_at')->update(['opened_at' => now()]);
        }
        $gif = base64_decode('R0lGODlhAQABAPAAAAAAAAAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==');
        return new Response($gif, 200, ['Content-Type' => 'image/gif', 'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0']);
    }

    /** GET only confirms: link scanners/prefetchers must not unsubscribe people. */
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
