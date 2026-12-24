<?php

namespace App\Services;

use App\Models\Setting as SettingModel;

class SettingService
{
    /**
     * Setting names whose values are credential material. getAll()
     * redacts these (F-P-30-07): the settings table is a flat
     * name => value store that also carries secrets (API keys,
     * tokens, passwords), and a bulk dump must not hand every value
     * to every caller. Single-key get() is unchanged — a caller that
     * names a key explicitly is the intended consumer of that key.
     */
    private const SENSITIVE_NAME_PATTERN = '/(secret|token|password|passwd|api[_-]?key|access[_-]?key|private[_-]?key|credential|auth[_-]?key)/i';

    /** Placeholder returned by getAll() in place of a sensitive value. */
    public const REDACTED = '[redacted]';

    public function get($name, $default = null)
    {
        // F-P-30-08: duplicate rows for one name used to resolve to
        // whichever row the storage engine returned first. Order by
        // id DESC so the most recently written row wins,
        // deterministically (the settings writers update-or-create
        // by name, so a duplicate is legacy residue; the newest row
        // is the live one).
        $setting = SettingModel::where('name', $name)->orderByDesc('id')->first();
        return $setting ? $setting->value : $default;
    }

    public function getAll(){
        $all = SettingModel::all()->pluck('value', 'name')->toArray();
        foreach ($all as $name => $value) {
            if (preg_match(self::SENSITIVE_NAME_PATTERN, (string) $name)) {
                $all[$name] = self::REDACTED;
            }
        }
        return $all;
    }
}
