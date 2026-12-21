<?php
$customerId = (int)($customer['id'] ?? 0);
$balanceDue = (float)($currentBalanceDue ?? 0.0);
?>
<div class="space-y-6 max-w-4xl mx-auto" x-data="{ showPaymentModal: false, payAmount: '<?= number_format($balanceDue, 2, '.', '') ?>' }">
    <!-- Top Bar -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <a href="<?= url('/customers') ?>" class="inline-flex items-center gap-1.5 text-xs font-bold text-slate-600 hover:text-slate-900">
            ← Back to Customers
        </a>

        <div class="flex items-center gap-2">
            <a href="<?= url("/customers/{$customerId}/milk-card") ?>" class="px-3.5 py-2 bg-blue-50 hover:bg-blue-100 text-blue-700 rounded-xl text-xs font-bold border border-blue-200 transition">
                📅 Milk Card
            </a>
            <?php if ($balanceDue > 0.009): ?>
                <button @click="payAmount = '<?= number_format($balanceDue, 2, '.', '') ?>'; showPaymentModal = true" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-xl text-xs font-black shadow-sm flex items-center gap-1.5">
                    <span>💰 Record Payment</span>
                </button>
            <?php else: ?>
                <span class="px-3.5 py-2 bg-emerald-100 text-emerald-800 rounded-xl text-xs font-black border border-emerald-300">
                    ✓ All Dues Settled
                </span>
            <?php endif; ?>
        </div>
    </div>

    <!-- Customer Balance Summary Card -->
    <div class="rounded-3xl border p-6 shadow-sm flex flex-col sm:flex-row sm:items-center justify-between gap-4 <?= $balanceDue > 0 ? 'bg-rose-50/70 border-rose-200' : 'bg-emerald-50/70 border-emerald-200' ?>">
        <div>
            <span class="text-[11px] font-black uppercase tracking-wider text-slate-500">Customer Account Ledger</span>
            <h1 class="text-2xl font-black text-slate-900 mt-0.5"><?= e($customer['name'] ?? 'Customer') ?></h1>
            <p class="text-xs text-slate-600 mt-1">
                Phone: <span class="font-mono font-bold"><?= e($customer['phone'] ?? '') ?></span>
                <?php if (!empty($customer['route_name'])): ?>
                    • Route: <strong><?= e($customer['route_name']) ?></strong>
                <?php endif; ?>
            </p>
        </div>

        <div class="text-left sm:text-right">
            <div class="text-xs font-bold uppercase tracking-wider text-slate-500">Current Balance Due</div>
            <div class="text-3xl font-black <?= $balanceDue > 0 ? 'text-rose-700' : 'text-emerald-700' ?>">
                <?= formatMoney($balanceDue) ?>
            </div>
        </div>
    </div>

    <!-- Chronological Ledger Entries -->
    <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden">
        <div class="px-6 py-4 border-b border-slate-100 flex items-center justify-between">
            <h2 class="text-base font-black text-slate-900">📒 Transaction History</h2>
            <span class="text-xs text-slate-500"><?= count($ledger) ?> entries</span>
        </div>

        <?php if (empty($ledger)): ?>
            <div class="p-10 text-center text-xs text-slate-500 italic">
                No invoices or payments recorded yet for this customer.
            </div>
        <?php else: ?>
            <div class="divide-y divide-slate-100">
                <?php foreach (array_reverse($ledger) as $entry): ?>
                    <?php
                        $entryType = (string)($entry['type'] ?? 'invoice');
                        $isInvoice = $entryType === 'invoice';
                        $isOpening = $entryType === 'opening_balance';
                        $isDebit = $isInvoice || $isOpening;
                    ?>
                    <div class="p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 hover:bg-slate-50 transition">
                        <div class="flex items-start gap-3">
                            <span class="w-9 h-9 rounded-full flex items-center justify-center font-black text-sm shrink-0 <?= $isOpening ? 'bg-amber-100 text-amber-800' : ($isInvoice ? 'bg-rose-100 text-rose-700' : 'bg-emerald-100 text-emerald-700') ?>">
                                <?= $isOpening ? '!' : ($isInvoice ? '↗' : '↙') ?>
                            </span>
                            <div>
                                <div class="font-bold text-sm text-slate-900">
                                    <?php if ($isInvoice && !empty($entry['id'])): ?>
                                        <a href="<?= url("/invoices/{$entry['id']}") ?>" class="hover:text-blue-700 hover:underline">
                                            <?= e($entry['description'] ?? '') ?>
                                        </a>
                                    <?php else: ?>
                                        <?= e($entry['description'] ?? '') ?>
                                    <?php endif; ?>
                                </div>
                                <div class="text-xs text-slate-500 mt-0.5 flex items-center gap-2 flex-wrap">
                                    <span class="font-mono"><?= formatDate($entry['date'] ?? '', 'd M Y') ?></span>
                                    <?php if ($isOpening): ?>
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold uppercase border bg-amber-100 text-amber-800 border-amber-300">
                                            Opening Balance
                                        </span>
                                    <?php elseif ($isInvoice): ?>
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold uppercase border <?= \App\Enums\PaymentStatus::from($entry['status'] ?? 'unpaid')->badgeClass() ?>">
                                            <?= \App\Enums\PaymentStatus::from($entry['status'] ?? 'unpaid')->label() ?>
                                        </span>
                                    <?php elseif (!empty($entry['notes'])): ?>
                                        <span class="italic text-slate-400">(<?= e($entry['notes']) ?>)</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <div class="flex items-center gap-3 self-end sm:self-center">
                            <div class="text-right">
                                <div class="text-sm font-black <?= $isDebit ? ($isOpening ? 'text-amber-700' : 'text-rose-700') : 'text-emerald-700' ?>">
                                    <?= $isDebit ? '+ ' . formatMoney($entry['debit'] ?? 0) : '- ' . formatMoney($entry['credit'] ?? 0) ?>
                                </div>
                                <div class="text-[11px] text-slate-500">
                                    Bal: <strong><?= formatMoney($entry['balance_after'] ?? 0) ?></strong>
                                </div>
                            </div>

                            <?php if ($isOpening): ?>
                                <a href="<?= url("/customers/{$customerId}/edit") ?>" class="px-2.5 py-1.5 rounded-lg bg-amber-50 hover:bg-amber-100 text-amber-800 border border-amber-200 font-bold text-[11px] transition">
                                    ✏️ Edit
                                </a>
                            <?php elseif (!$isInvoice && !empty($entry['id'])): ?>
                                <form method="POST" action="<?= url("/customers/{$customerId}/payment/{$entry['id']}/delete") ?>" onsubmit="return confirm('Void and delete this payment of <?= formatMoney($entry['credit'] ?? 0) ?>? Balances will be recalculated.');" class="inline">
                                    <?= \App\Core\Auth::csrfField() ?>
                                    <button type="submit" class="px-2.5 py-1.5 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 font-bold text-[11px] transition">
                                        🗑️ Void
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- Record Payment Modal -->
    <div x-show="showPaymentModal" x-cloak class="fixed inset-0 z-50 bg-slate-900/70 backdrop-blur-sm flex items-center justify-center p-4">
        <div @click.away="showPaymentModal = false" class="bg-white rounded-3xl max-w-md w-full p-6 md:p-8 shadow-2xl border border-slate-200">
            <div class="flex items-center justify-between pb-3 mb-4 border-b border-slate-100">
                <h3 class="text-lg font-black text-slate-900">Record Customer Payment</h3>
                <button @click="showPaymentModal = false" class="text-slate-400 hover:text-slate-700 font-bold">✕</button>
            </div>

            <div class="bg-slate-50 rounded-2xl p-3.5 border border-slate-200 mb-4 text-xs flex justify-between items-center">
                <span class="font-bold text-slate-700">Total Pending Balance Due:</span>
                <span class="font-black text-base text-rose-700"><?= formatMoney($balanceDue) ?></span>
            </div>

            <form method="POST" action="<?= url("/customers/{$customerId}/payment") ?>" class="space-y-4">
                <?= \App\Core\Auth::csrfField() ?>

                <div>
                    <div class="flex items-center justify-between mb-1">
                        <label class="block text-xs font-black uppercase text-slate-700">Payment Amount (₹) *</label>
                        <div class="flex items-center gap-1.5">
                            <button type="button" @click="payAmount = '<?= number_format($balanceDue, 2, '.', '') ?>'" class="px-2 py-0.5 rounded bg-emerald-100 text-emerald-800 text-[10px] font-bold">Full Due</button>
                            <button type="button" @click="payAmount = '<?= number_format(round($balanceDue / 2, 2), 2, '.', '') ?>'" class="px-2 py-0.5 rounded bg-sky-100 text-sky-800 text-[10px] font-bold">50% Partial</button>
                        </div>
                    </div>
                    <input type="number" step="0.01" min="0.01" max="<?= number_format($balanceDue, 2, '.', '') ?>" name="amount" x-model="payAmount" required class="w-full text-base font-black px-3.5 py-2.5 border-2 border-emerald-400 rounded-xl focus:ring-2 focus:ring-emerald-500">
                    <p class="text-[11px] text-slate-500 mt-1">Partial or full payment up to <?= formatMoney($balanceDue) ?> (overpayment not allowed).</p>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-black uppercase text-slate-700 mb-1">Payment Date *</label>
                        <input type="date" name="payment_date" required value="<?= date('Y-m-d') ?>" class="w-full text-xs font-bold px-3 py-2 border border-slate-300 rounded-xl">
                    </div>
                    <div>
                        <label class="block text-xs font-black uppercase text-slate-700 mb-1">Method *</label>
                        <select name="payment_method" class="w-full text-xs font-bold px-3 py-2 border border-slate-300 rounded-xl bg-slate-50">
                            <option value="cash">Cash in Hand</option>
                            <option value="upi">UPI / QR</option>
                            <option value="bank_transfer">Bank Transfer</option>
                            <option value="cheque">Cheque</option>
                        </select>
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-black uppercase text-slate-700 mb-1">Reference / UTR Number</label>
                    <input type="text" name="reference_no" placeholder="e.g. UPI-984321..." class="w-full text-xs px-3.5 py-2 border border-slate-300 rounded-xl">
                </div>

                <div>
                    <label class="block text-xs font-black uppercase text-slate-700 mb-1">Notes</label>
                    <input type="text" name="notes" placeholder="e.g. Partial payment collected" class="w-full text-xs px-3.5 py-2 border border-slate-300 rounded-xl">
                </div>

                <button type="submit" class="w-full py-3 bg-emerald-600 hover:bg-emerald-700 text-white rounded-xl font-black text-sm shadow-md transition">
                    ✓ Confirm & Save Payment
                </button>
            </form>
        </div>
    </div>
</div>
