<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $hash
 * @property string $directive
 * @property string $blocked_uri
 * @property string $document_path
 * @property string|null $source_file
 * @property int|null $line
 * @property string|null $sample
 * @property int $count
 */
final class CspReport extends Model
{
    public const MAX_ROWS = 1000;

    protected $table = 'csp_reports';
}
