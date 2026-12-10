<?php

namespace App\Support;

/*
    How the app making this request buys Barya.

    Two builds of the app use one server. The APK pays the way BILLING_MODE
    says. The Play Store build says so in X-Kaya-Store, and Google allows it
    Google Play Billing and nothing else, so it never hears about the QR:

      play  a Play Store build, once the server can check its purchases
      off   a Play Store build before that; nothing is sold
*/
final class TopUpMode
{
    public static function current(): string
    {
        $mode = (string) config('kaya.credits.billing');

        if (request()->header('X-Kaya-Store') !== 'play') {
            return $mode;
        }

        return self::playReady() ? 'play' : 'off';
    }

    /** Whether Google Play purchases can be checked and credited. */
    public static function playReady(): bool
    {
        return config('kaya.credits.billing') === 'play'
            || filled(config('kaya.credits.play.service_account'));
    }
}
