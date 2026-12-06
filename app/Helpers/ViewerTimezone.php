<?php

namespace App\Helpers;

use DateTimeZone;
use Illuminate\Http\Request;

final class ViewerTimezone
{
    /**
     * The browser reports its timezone in the tz cookie (set in app.js); without a valid
     * one the app timezone is used.
     */
    public static function fromRequest(Request $request): string
    {
        $timezone = $request->cookie('tz');

        if (! is_string($timezone) || preg_match('/^[A-Za-z0-9_+\-\/]{1,64}$/', $timezone) !== 1) {
            return (string) config('app.timezone');
        }

        try {
            return (new DateTimeZone($timezone))->getName();
        } catch (\Exception) {
            return (string) config('app.timezone');
        }
    }
}
