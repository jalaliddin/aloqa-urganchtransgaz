<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One Excel import of historical dismantling rows, with the outcome of every row. */
class HistoricalImportBatch extends Model
{
    protected $fillable = ['organization_id', 'original_name', 'rows_total', 'rows_accepted', 'rows_rejected', 'rows_review', 'report', 'created_by'];

    protected function casts(): array
    {
        return ['report' => 'array'];
    }

    public function records(): HasMany
    {
        return $this->hasMany(HistoricalDismantling::class, 'import_batch_id');
    }
}
