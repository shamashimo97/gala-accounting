<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One hand-over of an issued document to the ASP (or the outbox). Documents themselves never change. */
class EInvoiceSubmission extends Model
{
    protected $table = 'einvoice_submissions';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['response' => 'array'];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }
}
