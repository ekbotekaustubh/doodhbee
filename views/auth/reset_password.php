<div class="bg-slate-850 bg-slate-800/80 rounded-3xl border border-slate-700 p-6 md:p-8 shadow-2xl backdrop-blur">
    <h2 class="text-xl font-black text-white text-center mb-1">Reset Password</h2>
    <p class="text-xs text-slate-400 text-center mb-6">Enter the 6-digit verification code sent to your email and choose a new password.</p>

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

    <form method="POST" action="<?= url('/reset-password') ?>" class="space-y-4">
        <?= \App\Core\Auth::csrfField() ?>
        <?php if (!empty($token)): ?>
            <input type="hidden" name="token" value="<?= e($token) ?>">
        <?php endif; ?>

        <div>
            <label class="block text-xs font-black uppercase text-slate-300 mb-1">Registered Email *</label>
            <input type="email" name="email" required value="<?= e($email ?? '') ?>" placeholder="dairy@example.com" class="w-full text-sm font-semibold px-4 py-2.5 bg-slate-900 border border-slate-700 text-white rounded-xl focus:ring-2 focus:ring-blue-500">
        </div>

        <?php if (empty($token)): ?>
            <div>
                <label class="block text-xs font-black uppercase text-slate-300 mb-1">6-Digit Verification Code *</label>
                <input type="text" name="code" required maxlength="6" pattern="[0-9]{6}" placeholder="123456" class="w-full text-sm font-mono font-bold tracking-widest px-4 py-2.5 bg-slate-900 border border-slate-700 text-white rounded-xl focus:ring-2 focus:ring-blue-500">
            </div>
        <?php endif; ?>

        <div>
            <label class="block text-xs font-black uppercase text-slate-300 mb-1">New Password *</label>
            <input type="password" name="new_password" required minlength="6" placeholder="Minimum 6 characters" class="w-full text-sm font-semibold px-4 py-2.5 bg-slate-900 border border-slate-700 text-white rounded-xl focus:ring-2 focus:ring-blue-500">
        </div>

        <div>
            <label class="block text-xs font-black uppercase text-slate-300 mb-1">Confirm New Password *</label>
            <input type="password" name="confirm_password" required minlength="6" placeholder="Re-enter new password" class="w-full text-sm font-semibold px-4 py-2.5 bg-slate-900 border border-slate-700 text-white rounded-xl focus:ring-2 focus:ring-blue-500">
        </div>

        <button type="submit" class="tap-target w-full py-3.5 bg-blue-600 hover:bg-blue-700 text-white rounded-xl font-black text-sm shadow-lg transition">
            Reset Password
        </button>
    </form>

    <div class="mt-6 pt-4 border-t border-slate-700/60 flex items-center justify-between text-xs text-slate-400">
        <a href="<?= url('/login') ?>" class="font-bold text-blue-400 hover:underline">← Back to Sign In</a>
        <a href="<?= url('/forgot-password') ?>" class="font-bold text-slate-300 hover:underline">Resend code</a>
    </div>
</div>
