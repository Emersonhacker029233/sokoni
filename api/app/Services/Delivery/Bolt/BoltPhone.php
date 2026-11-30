<?php

namespace App\Services\Delivery\Bolt;

/**
 * Bolt books a ride only for a rider phone that is a mobile number in
 * E.164 (INVALID_PHONE_NUMBER otherwise). Sokoni's rider is the shop, so
 * its number is checked before the shop can accept a Bolt delivery order
 * (DeliveryJobService::ensureShopPhoneForBolt) and again at booking.
 */
final class BoltPhone
{
    /** A Tanzanian mobile number in E.164: +255, then 6 or 7, then 8 digits. */
    public const MOBILE_E164 = '/^\+255[67]\d{8}$/';

    /**
     * The first candidate that is, or tidies up to, a Tanzanian mobile in
     * E.164 ("0754 123 456", "255754123456" and "+255 754-123-456" all
     * become "+255754123456"). Null when none is.
     */
    public static function mobile(?string ...$candidates): ?string
    {
        foreach ($candidates as $raw) {
            $compact = (string) preg_replace('/[\s\-().]/', '', (string) $raw);
            $e164 = match (true) {
                preg_match('/^\+255\d{9}$/', $compact) === 1 => $compact,
                preg_match('/^255\d{9}$/', $compact) === 1 => '+'.$compact,
                preg_match('/^0\d{9}$/', $compact) === 1 => '+255'.substr($compact, 1),
                default => null,
            };
            if ($e164 !== null && preg_match(self::MOBILE_E164, $e164) === 1) {
                return $e164;
            }
        }

        return null;
    }
}
