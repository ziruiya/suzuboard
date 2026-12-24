<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class LogEntry extends Model
{
    protected $table = 'log_entries';
    protected $primaryKey = 'entry_id';
    protected $guarded = ['entry_id', 'config_version', 'created_at', 'updated_at'];
    protected $attributes = ['shared_flag' => 'unknown', 'config_version' => 1];

    protected function asDateTime($value)
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value)) {
            return Carbon::createFromFormat('Y-m-d H:i:s', $value, 'UTC');
        }

        if (is_string($value)) {
            // F-P-13-09: every other string form (ISO8601 with T/Z,
            // fractional seconds, explicit offsets) is also read as a
            // UTC instant, so one field never mixes two timezone
            // conventions. Strings Carbon cannot parse keep the
            // parent behaviour.
            try {
                return Carbon::parse($value, 'UTC');
            } catch (\Throwable) {
                return parent::asDateTime($value);
            }
        }

        return parent::asDateTime($value);
    }

    public function freshTimestamp()
    {
        return now('UTC');
    }
}
