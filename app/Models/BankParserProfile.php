<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** How one bank lays out its statement files: which column is which, the date format, the sign of money out. */
class BankParserProfile extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['columns' => 'array', 'invert_sign' => 'boolean'];
    }

    /** @return array{columns: array<string, string>, date_format: ?string, invert_sign: bool} */
    public function options(): array
    {
        return ['columns' => array_filter($this->columns ?? []), 'date_format' => $this->date_format, 'invert_sign' => $this->invert_sign];
    }
}
