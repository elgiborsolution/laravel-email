<?php

namespace ESolution\LaravelEmail\Http\Controllers;

use Illuminate\Http\Request;
use ElgiborSolution\Support\Http\ApiResponse;
use Illuminate\Routing\Controller;
use ESolution\LaravelEmail\Models\EmailTemplate;

class TemplateController extends Controller
{
    /** Create an email template. */
    public function store(Request $r)
    {
        $data = $r->validate([
            'name' => 'required|string|unique:le_email_templates,name',
            // subject/from_* end up in mail headers: no CR/LF (header injection).
            'subject' => ['required', 'string', 'not_regex:/[\r\n]/'],
            'html' => 'nullable|string',
            'text' => 'nullable|string',
            'from_email' => ['nullable', 'email', 'not_regex:/[\r\n]/'],
            'from_name' => ['nullable', 'string', 'not_regex:/[\r\n]/'],
        ]);
        $template = EmailTemplate::create($data);

        return ApiResponse::enabled() ? ApiResponse::created($template) : $template;
    }

    /** List email templates, newest first (50 per page). */
    public function index()
    {
        $page = EmailTemplate::query()->latest()->paginate(50);

        return ApiResponse::enabled() ? ApiResponse::paginated($page) : $page;
    }
}
