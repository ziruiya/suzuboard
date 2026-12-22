<?php

return [
    /*
     * Exposed user_id fix (enable_exposed_user_count_fix)
     *
     * Purpose: when enabled, the API resources TicketResource,
     * TrafficLogResource and InviteCodeResource omit the user_id
     * field from their output, so user ids are not exposed through
     * those responses.
     *
     * How to enable: set HIDDEN_FEATURE_EXPOSED_USER_COUNT_FIX=true
     * in .env (plain boolean; accepted truthy values follow
     * FILTER_VALIDATE_BOOLEAN, e.g. true/1/yes/on).
     *
     * Default: disabled (false). With the flag disabled, user_id is
     * output exactly as before; this preserves the historical
     * default behaviour (previously the flag could only be turned on
     * by matching an undocumented magic string, so it was off unless
     * that value was deliberately set).
     */
    'enable_exposed_user_count_fix' => filter_var(env('HIDDEN_FEATURE_EXPOSED_USER_COUNT_FIX', false), FILTER_VALIDATE_BOOLEAN),
];
