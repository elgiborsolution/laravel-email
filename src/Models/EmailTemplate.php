<?php

namespace ESolution\LaravelEmail\Models;

use ESolution\LaravelEmail\Database\Factories\EmailTemplateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EmailTemplate extends Model
{
    use HasFactory;

    protected $table = 'le_email_templates';
    protected $fillable = ['name','subject','html','text','from_email','from_name'];

    protected static function newFactory(): EmailTemplateFactory
    {
        return EmailTemplateFactory::new();
    }
}
