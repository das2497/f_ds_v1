<?php

namespace App\Models;

use Database\Factories\PolicyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A super admin's version of a policy page. Without a row, the page shows
 * its original text (see PolicyPage).
 */
#[Fillable(['slug', 'heading', 'description', 'content'])]
class Policy extends Model
{
    /** @use HasFactory<PolicyFactory> */
    use HasFactory;
}
