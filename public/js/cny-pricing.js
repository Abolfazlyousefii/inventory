(function (root) {
    'use strict';
    const latin = value => String(value ?? '').trim().replace(/[۰-۹]/g, c => '۰۱۲۳۴۵۶۷۸۹'.indexOf(c)).replace(/[٠-٩]/g, c => '٠١٢٣٤٥٦٧٨٩'.indexOf(c)).replace(/٫/g, '.');
    function quote(value, rate, margin = '30', formula = {buffer_bp:200, rounding_step_rial:10000, rounding_mode:'ceil'}) {
        const text = latin(value);
        if (!/^\d{1,6}(?:\.\d{1,4})?$/.test(text)) throw Error('مبلغ مثبت با حداکثر چهار رقم اعشار وارد کنید.');
        const [whole, fraction = ''] = text.split('.');
        const units = BigInt(whole) * 10000n + BigInt(fraction.padEnd(4, '0'));
        if (units < 1n || units > 1000000000n || !Number.isInteger(rate) || rate < 1 || rate > 100000000) throw Error('مبلغ یوانی یا نرخ معتبر نیست.');
        const percent = latin(margin);
        if (!/^\+?(?:0|[1-9]\d?)(?:\.\d{1,2})?$/.test(percent)) throw Error('درصد سود باید بیشتر از صفر و حداکثر ۹۹ با دو رقم اعشار باشد.');
        const [wholePercent, decimalPercent = ''] = percent.replace(/^\+/, '').split('.');
        const basisPoints = BigInt(wholePercent) * 100n + BigInt(decimalPercent.padEnd(2, '0') || '0');
        if (basisPoints < 1n || basisPoints > 9900n) throw Error('درصد سود باید بیشتر از صفر و حداکثر ۹۹ باشد.');
        const denominator = 10000n - basisPoints;
        const base = units * BigInt(rate);
        const buy = (base + 5000n) / 10000n;
        const {buffer_bp:buffer, rounding_step_rial:stepValue, rounding_mode:mode} = formula;
        if (!Number.isInteger(buffer) || buffer < 0 || buffer > 10000 || !Number.isInteger(stepValue) || stepValue < 10 || stepValue > 1000000000 || stepValue % 10 || !['ceil','nearest','floor'].includes(mode)) throw Error('تنظیمات فرمول نامعتبر است.');
        const step = BigInt(stepValue), factor = 10000n + BigInt(buffer);
        const divisor = 10000n * denominator * step;
        const numerator = base * factor;
        const offset = mode === 'ceil' ? divisor-1n : mode === 'nearest' ? divisor/2n : 0n;
        const sale = ((numerator + offset) / divisor) * step;
        if (sale < 1n) throw Error('قیمت پس از گردکردن باید بیشتر از صفر باشد.');
        const micro = (units * factor * 100n + denominator / 2n) / denominator;
        return { buy: Number(buy), sale: Number(sale), saleCny: `${micro / 1000000n}.${String(micro % 1000000n).padStart(6, '0')}`, units: Number(units), amount: text };
    }
    const api = { quote, latin };
    if (typeof module === 'object' && module.exports) module.exports = api;
    else root.AriyaCny = api;
})(typeof window === 'undefined' ? {} : window);
