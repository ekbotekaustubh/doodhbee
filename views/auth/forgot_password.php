<div class="bg-slate-850 bg-slate-800/80 rounded-3xl border border-slate-700 p-6 md:p-8 shadow-2xl backdrop-blur">
    <h2 class="text-xl font-black text-white text-center mb-1">Forgot Password</h2>
    <p class="text-xs text-slate-400 text-center mb-6">Enter your registered email address or phone number to receive a reset code from hello@doodhbee.com.</p>

    <?php if (!empty($error)): ?>
        <div class="mb-4 p-3 bg-rose-950 border border-rose-800 text-rose-300 rounded-xl text-xs font-semibold">
            ⚠ <?= e($error) ?>
        </div>
    <?php endif; ?>

    <?php if (!empty($success)): ?>
        <div class="mb-4 p-3 bg-emerald-950 border border-emerald-800 text-emerald-300 rounded-xl text-xs font-semibold">
            ✓ <?= e($success) ?>
        </div>
    <?php endif; ?>

    <form method="POST" action="<?= url('/forgot-password') ?>" class="space-y-4">
        <?= \App\Core\Auth::csrfField() ?>

        <div>
            <label class="block text-xs font-black uppercase text-slate-300 mb-1">Registered Email or Phone *</label>
            <input type="text" name="email" required placeholder="e.g. dairy@example.com or 9876543210" class="w-full text-sm font-semibold px-4 py-3 bg-slate-900 border border-slate-700 text-white rounded-xl focus:ring-2 focus:ring-blue-500">
        </div>

        <button type="submit" class="tap-target w-full py-3.5 bg-blue-600 hover:bg-blue-700 text-white rounded-xl font-black text-sm shadow-lg transition">
            Send Reset Code
        </button>
    </form>

    <div class="mt-6 pt-4 border-t border-slate-700/60 flex items-center justify-between text-xs text-slate-400">
        <a href="<?= url('/login') ?>" class="font-bold text-blue-400 hover:underline">← Back to Sign In</a>
        <a href="<?= url('/reset-password') ?>" class="font-bold text-slate-300 hover:underline">Have a code?</a>
    </div>
</div>
