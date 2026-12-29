<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Website attribution is a document label, never a change to staff visibility or ownership. */
final class SiteInvoiceSeller
{
    public const USERNAME = 'ariya_site';
    public const LABEL = 'فروش از طریق سایت';

    public static function matches(?int $orderId, ?int $sellerId): bool
    {
        if ($orderId <= 0) {
            return false;
        }

        // Older imports had no seller. New ones use a non-login service account.
        // A later reassignment keeps the order ID but takes precedence over this label.
        return $sellerId === null || $sellerId === self::serviceAccountId();
    }

    private static function serviceAccountId(): ?int
    {
        // Invoice lists often fetch only id and name, and archived usernames are masked.
        return once(static function (): ?int {
            $id = DB::table('users')->where('username', self::USERNAME)->value('id');

            return $id === null ? null : (int) $id;
        });
    }

    /** The seller alias must join the effective seller, including the preinvoice fallback. */
    public static function nameSql(string $invoiceAlias, string $sellerAlias): string
    {
        foreach ([$invoiceAlias, $sellerAlias] as $alias) {
            if (! preg_match('/\A[a-zA-Z_]\w*\z/', $alias)) {
                throw new InvalidArgumentException('Expected a table alias.');
            }
        }
        $staff = ArchivedUsers::nameSql("{$sellerAlias}.id", "{$sellerAlias}.name");

        return "CASE WHEN {$invoiceAlias}.external_order_id > 0 AND "
            ."(({$invoiceAlias}.seller_id IS NULL AND {$sellerAlias}.id IS NULL) "
            ."OR {$sellerAlias}.username = '".self::USERNAME."') THEN '".self::LABEL."' ELSE {$staff} END";
    }
}
