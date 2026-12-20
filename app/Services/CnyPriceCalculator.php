<?php

namespace App\Services;

use InvalidArgumentException;

final class CnyPriceCalculator
{
    public const POLICY = 'margin30-buffer2-ceil1000-v2';

    public function units(string $amount): int
    {
        $text=strtr(trim($amount),array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩٫',-1,PREG_SPLIT_NO_EMPTY),str_split('01234567890123456789.')));
        if(!preg_match('/^\d{1,6}(?:\.\d{1,4})?$/D',$text)) throw new InvalidArgumentException('قیمت یوانی باید عدد مثبت با حداکثر چهار رقم اعشار باشد.');
        [$whole,$fraction]=array_pad(explode('.',$text),2,'');
        $units=(int)$whole*10000+(int)str_pad($fraction,4,'0');
        if($units<1 || $units>1000000000)throw new InvalidArgumentException('قیمت یوانی باید بیشتر از صفر و حداکثر ۱۰۰٬۰۰۰ یوان باشد.');
        return $units;
    }

    public function amount(int $units): string
    {
        return intdiv($units,10000).'.'.str_pad((string)($units%10000),4,'0',STR_PAD_LEFT);
    }

    public const DEFAULT_FORMULA = ['buffer_bp'=>200, 'rounding_step_rial'=>10000, 'rounding_mode'=>'ceil'];

    public function marginFromPolicy(?string $policy): ?string
    {
        if (!$this->formulaFromPolicy($policy)) return null;
        if (!preg_match('/^margin((?:0|[1-9]\d?)(?:\.\d{1,2})?)-/', $policy ?? '', $match)) return null;
        try { $this->marginBasisPoints($match[1]); } catch (InvalidArgumentException) { return null; }
        return $match[1];
    }

    /** Historical policy is self-contained; never reinterpret an old purchase with today's formula. */
    public function formulaFromPolicy(?string $policy): ?array
    {
        if ($policy === 'margin30-buffer2-round1000-v1') return array_replace(self::DEFAULT_FORMULA, ['rounding_mode'=>'nearest']);
        if (preg_match('/^margin(?:0|[1-9]\d?)(?:\.\d{1,2})?-buffer2-ceil1000-v2$/D', $policy ?? '')) return self::DEFAULT_FORMULA;
        if (!preg_match('/^margin(?:0|[1-9]\d?)(?:\.\d{1,2})?-bp(\d{1,5})-(ceil|nearest|floor)(\d{1,10})r-v3$/D', $policy ?? '', $m)) return null;
        $formula = ['buffer_bp'=>(int)$m[1], 'rounding_step_rial'=>(int)$m[3], 'rounding_mode'=>$m[2]];
        return $this->validFormula($formula) ? $formula : null;
    }

    private function validFormula(array $formula): bool
    {
        return is_int($formula['buffer_bp'] ?? null) && $formula['buffer_bp'] >= 0 && $formula['buffer_bp'] <= 10000
            && is_int($formula['rounding_step_rial'] ?? null) && $formula['rounding_step_rial'] >= 10 && $formula['rounding_step_rial'] <= 1000000000
            && $formula['rounding_step_rial'] % 10 === 0 && in_array($formula['rounding_mode'] ?? null, ['ceil','nearest','floor'], true);
    }

    /** Validate and normalize a selected margin using the same rules as calculate(). */
    public function marginBasisPoints(string $margin): int
    {
        $text = strtr(trim($margin), array_combine(preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩٫', -1, PREG_SPLIT_NO_EMPTY), str_split('01234567890123456789.')));
        if (!preg_match('/^\+?(?:0|[1-9]\d?)(?:\.\d{1,2})?$/D', $text)) throw new InvalidArgumentException('درصد سود باید بیشتر از صفر و حداکثر ۹۹ با دو رقم اعشار باشد.');
        [$whole, $fraction] = array_pad(explode('.', ltrim($text, '+')), 2, '');
        $points = (int)$whole * 100 + (int)str_pad($fraction, 2, '0');
        if ($points < 1 || $points > 9900) throw new InvalidArgumentException('درصد سود باید بیشتر از صفر و حداکثر ۹۹ باشد.');
        return $points;
    }

    public function calculate(string $amount,int $rateRial,string $margin='30',array $formula=self::DEFAULT_FORMULA): array
    {
        $units=$this->units($amount);
        if($rateRial<1 || $rateRial>100000000)throw new InvalidArgumentException('نرخ یوان معتبر نیست.');
        if (!$this->validFormula($formula)) throw new InvalidArgumentException('تنظیمات فرمول نامعتبر است.');
        $basisPoints=$this->marginBasisPoints($margin);
        $denominator=10000-$basisPoints;
        $base=$units*$rateRial;
        $factor=10000+$formula['buffer_bp'];
        $step=$formula['rounding_step_rial'];
        $saleMicro=$this->roundedRatio($units,$factor*100,$denominator);
        $percent=intdiv($basisPoints,100).($basisPoints%100 ? '.'.rtrim(str_pad((string)($basisPoints%100),2,'0',STR_PAD_LEFT),'0') : '');
        $policy=$formula == self::DEFAULT_FORMULA ? 'margin'.$percent.'-buffer2-ceil1000-v2'
            : 'margin'.$percent.'-bp'.$formula['buffer_bp'].'-'.$formula['rounding_mode'].$step.'r-v3';
        [$quotient,$remainder]=$this->ratio($base,$factor,10000*$denominator*$step);
        $divisor=10000*$denominator*$step;
        if (($formula['rounding_mode']==='ceil' && $remainder>0) || ($formula['rounding_mode']==='nearest' && $remainder>=intdiv($divisor+1,2))) $quotient++;
        return ['buy_cny_units'=>$units,'buy_cny'=>$this->amount($units),'sale_cny'=>intdiv($saleMicro,1000000).'.'.str_pad((string)($saleMicro%1000000),6,'0',STR_PAD_LEFT),
            'buy_rial'=>$this->roundedRatio($base,1,10000), 'sell_rial'=>$quotient*$step,'policy'=>$policy];
    }

    private function roundedRatio(int $number,int $multiplier,int $divisor): int
    {
        [$quotient,$remainder]=$this->ratio($number,$multiplier,$divisor);
        return $quotient + (int)($remainder>=intdiv($divisor+1,2));
    }

    /** Exact integer multiplication/division without intermediate overflow (binary doubling). */
    private function ratio(int $number,int $multiplier,int $divisor): array
    {
        $q=intdiv($number,$divisor); $r=$number%$divisor; $out=0; $rem=0;
        while ($multiplier>0) {
            if ($multiplier%2) { $sum=$rem+$r; $out+=$q+intdiv($sum,$divisor); $rem=$sum%$divisor; }
            $multiplier=intdiv($multiplier,2);
            if ($multiplier>0) { $sum=$r*2; $q=$q*2+intdiv($sum,$divisor); $r=$sum%$divisor; }
        }
        return [$out,$rem];
    }
}
