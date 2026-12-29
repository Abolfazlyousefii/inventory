// Keep the finance desk's existing matching and inquiry checks for both receipt sources.
(() => {
    const form = document.getElementById('sw-review');
    if (!form) return;
    const choices = form.querySelectorAll('[data-prior-receipt]');
    const credit = form.querySelector('#sw-credit-summary');
    const balance = form.querySelector('#sw-open-balance[data-initial-balance]');
    const defer = form.querySelector('#sf-defer');
    const received = form.querySelector('#sf-cash');
    const number = new Intl.NumberFormat('fa-IR');
    let appliedCredit = 0n;
    // Reusing an existing receipt does not create another credit in the ledger.
    function showExposure() {
        if (!credit && !balance) return;
        let cash = appliedCredit, cheques = 0n;
        for (const select of choices) {
            if (!select.value || select.matches(':disabled')) continue;
            const row = select.closest('.sw-receipt');
            if (select.dataset.priorReceipt === 'cash') {
                cash += BigInt(row.querySelector('[data-expected]').dataset.expected);
            } else {
                cheques += BigInt(row.dataset.value);
            }
        }
        if (balance) {
            const after = BigInt(balance.dataset.initialBalance) + cash + cheques;
            balance.textContent = after === 0n ? 'تسویه'
                : after > 0n ? number.format(after) + ' بدهکار' : number.format(-after) + ' بستانکار';
        }
        if (!credit) return;
        // When pending cheques count towards the ceiling, their amount is already in the forecast.
        // For ordinary sales this panel already counts every agreed cheque, even if not yet handed over.
        // Only the unpaid cash increases that forecast. A prior cash receipt is already counted above.
        let unpaid = 0n;
        if (defer?.checked && received) {
            const entered = window.RialInput.raw(received.value) || '0';
            const expected = BigInt(received.dataset.expected) - cash;
            if (/^\d{1,18}$/.test(entered) && BigInt(entered) <= expected) unpaid = expected - BigInt(entered);
        }
        const reused = cash + unpaid + (credit.dataset.checks === '1' ? 0n : cheques);
        const change = reused - BigInt(credit.dataset.priorOffset);
        const projected = BigInt(credit.dataset.baseProjected) + (change > 0n ? change : 0n);
        const excess = projected - BigInt(credit.dataset.limit);
        credit.querySelector('[data-credit="projected"]').textContent = number.format(projected);
        credit.querySelector('[data-credit="excess"]').textContent = number.format(excess > 0n ? excess : 0n);
        credit.querySelector('.sw-limit-status').hidden = excess <= 0n;
    }
    for (const select of choices) {
        const row = select.closest('.sw-receipt');
        const cash = select.dataset.priorReceipt === 'cash';
        const fields = cash
            ? [row.querySelector('#sf-cash'), row.querySelector('[name="cash_reference"]')]
            : [row.querySelector('[data-bank]'), row.querySelector('[data-number]')];
        let draft = fields.map(field => field.value);
        let usingPrior = false;
        const update = () => {
            const option = select.selectedOptions[0];
            const chosen = !!option?.value;
            if (!usingPrior && chosen) draft = fields.map(field => field.value);
            const values = !chosen ? draft : cash
                ? [fields[0].dataset.expected, '']
                : [option.dataset.bankName, option.dataset.serial];
            if (cash) {
                row.querySelector('#sw-received').hidden = chosen;
                row.querySelector('[data-prior-hint]').hidden = !chosen;
                fields[1].closest('label').hidden = chosen;
            } else {
                row.querySelector('[data-new-label]').hidden = chosen;
                row.querySelector('[data-prior-label]').hidden = !chosen;
                const extra = row.querySelector('.sf-extra');
                extra.hidden = chosen;
                for (const input of extra.querySelectorAll('input')) input.disabled = chosen;
                row.querySelector('input[type="checkbox"]').checked = false;
            }
            fields.forEach((field, index) => {
                field.value = values[index];
                // Keep the approved cash amount in the post; all other details come from the locked receipt.
                field.readOnly = chosen;
                field.disabled = chosen && (!cash || index !== 0);
                field.dispatchEvent(new Event('input', {bubbles:true}));
            });
            usingPrior = chosen;
            showExposure();
        };
        select.addEventListener('change', update);
        if (select.value) {
            const confirmation = !cash && row.querySelector('input[type="checkbox"]');
            const confirmed = defer?.checked && confirmation?.checked;
            update();
            if (confirmed) {
                confirmation.checked = true;
                confirmation.dispatchEvent(new Event('input', {bubbles:true}));
            }
        }
    }
    form.addEventListener('sw:credit-applied', event => {
        appliedCredit = event.detail;
        showExposure();
    });
    if (defer && credit) {
        defer.addEventListener('change', showExposure);
        received?.addEventListener('input', showExposure);
    }
    window.addEventListener('pageshow', showExposure);
})();
