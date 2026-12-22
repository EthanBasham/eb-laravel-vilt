<?php

use App\Models\Finance\BankTransaction;

it('knows a payer whatever the reference on its transfers', function () {
    expect(BankTransaction::keyFor(null, 'Zelle ACME, LLC, Ref: AB31PPNXC'))->toBe('zelle acme llc')
        ->and(BankTransaction::keyFor(null, 'From Share 0007 REF # 24893826'))->toBe('from share')
        ->and(BankTransaction::keyFor(null, 'Refund: Shoes'))->toBe('refund shoes');
});
