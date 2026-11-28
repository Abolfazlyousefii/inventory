<?php

namespace App\Services;

use Illuminate\Support\Collection;

class ChequeCoverage
{
    /** Independent date projection: no previous deficit or future funding is reused. */
    public function day(Collection $entries, string $date): array
    {
        $rows=$entries->filter(fn($entry)=>$entry->status!=='cancelled' && $entry->calendarDate()===$date);
        $incoming=(int)$rows->where('kind','deposit')->reject(fn($entry)=>$entry->isBounced())->sum('amount');
        // A bounced outgoing cheque remains a liability until separately settled.
        $outgoing=(int)$rows->whereIn('kind',['issued','promise'])->sum('amount');
        return ['incoming'=>$incoming,'outgoing'=>$outgoing,'funded'=>min($incoming,$outgoing),
            'shortfall'=>max(0,$outgoing-$incoming),'surplus'=>max(0,$incoming-$outgoing)];
    }

    public function balance(Collection $entries, string $through): array
    {
        $rows = $entries->filter(fn ($r) => $r->status !== 'cancelled' && $r->calendarDate() <= $through);
        $incoming = (int) $rows->where('kind', 'deposit')->reject(fn($e)=>$e->isBounced())->sum('amount');
        $outgoing = (int) $rows->whereIn('kind', ['issued','promise'])->sum('amount');

        return ['incoming' => $incoming, 'outgoing' => $outgoing, 'balance' => $incoming - $outgoing, 'shortfall' => max(0, $outgoing - $incoming)];
    }
}
