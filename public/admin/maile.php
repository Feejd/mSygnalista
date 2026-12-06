<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/poczta.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

wymagajUprawnienia('audit.read');

const MAILI_NA_STRONE = 20;

$wszystkich = (int) db()->query('SELECT COUNT(*) FROM email_log')->fetchColumn();
$stron = max(1, (int) ceil($wszystkich / MAILI_NA_STRONE));
$strona = min($stron, filter_var($_GET['strona'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1);

$maile = db()->query(
    'SELECT id, recipient, subject, body, status, error, created_at FROM email_log
     ORDER BY created_at DESC, id DESC LIMIT ' . MAILI_NA_STRONE . ' OFFSET ' . (($strona - 1) * MAILI_NA_STRONE)
)->fetchAll();

// linki do naszej strony w treści maila stają się klikalne (tylko tryb pokazowy)
function tekstZLinkami(string $tekst): string
{
    $baza = preg_quote(rtrim(adresStrony(''), '/'), '/');
    return preg_replace_callback('/' . $baza . '\/[^\s<]*/', fn ($m) => '<a href="' . $m[0] . '" class="text-mobiRed font-semibold break-all">' . $m[0] . '</a>', e($tekst));
}

$etykiety = [
    'sent' => ['Wysłany', 'bg-emerald-50 text-emerald-700'],
    'failed' => ['Błąd wysyłki', 'bg-red-50 text-red-700'],
    'logged' => ['Tryb pokazowy', 'bg-amber-50 text-amber-700'],
];

$tytul = 'Maile';
require __DIR__ . '/../../includes/header.php';
?>
<h1 class="text-2xl sm:text-3xl font-extrabold text-gray-900 mb-2">Wysłane maile</h1>
<p class="text-mobiTextMuted mb-6">
    <?= smtpSkonfigurowane()
        ? 'Wysyłka przez SMTP jest włączona. Treść wysłanych maili nie jest przechowywana.'
        : 'Tryb pokazowy: SMTP nie jest skonfigurowane, więc maile nie wychodzą - ich treść jest widoczna poniżej.' ?>
</p>

<?= menuAdmina('maile.php') ?>

<?php if (!$maile): ?>
    <p class="bg-white border border-gray-200 rounded-3xl p-5 text-sm text-mobiTextMuted">Brak maili.</p>
<?php endif; ?>

<ul class="space-y-3">
    <?php foreach ($maile as $m): ?>
        <li class="bg-white border border-gray-200 rounded-3xl p-5 shadow-sm">
            <div class="flex flex-wrap justify-between items-start gap-2">
                <div>
                    <p class="font-semibold text-gray-900"><?= e($m['subject']) ?></p>
                    <p class="text-xs text-mobiTextMuted break-all">do: <?= e($m['recipient']) ?> · <?= e(date('d.m.Y H:i', strtotime($m['created_at']))) ?></p>
                </div>
                <span class="text-xs font-semibold px-2 py-1 rounded-lg <?= $etykiety[$m['status']][1] ?? '' ?>"><?= e($etykiety[$m['status']][0] ?? $m['status']) ?></span>
            </div>
            <?php if ($m['error']): ?>
                <p class="text-xs text-red-700 mt-2"><?= e($m['error']) ?></p>
            <?php endif; ?>
            <?php if ($m['body'] !== null): ?>
                <details class="mt-3 text-sm">
                    <summary class="cursor-pointer text-xs font-semibold text-mobiTextMuted">Pokaż treść</summary>
                    <pre class="mt-2 whitespace-pre-wrap font-sans bg-gray-50 border border-gray-200 rounded-2xl p-4"><?= tekstZLinkami($m['body']) ?></pre>
                </details>
            <?php endif; ?>
        </li>
    <?php endforeach; ?>
</ul>

<?php if ($stron > 1): ?>
    <nav class="flex justify-between items-center gap-3 mt-4 text-sm" aria-label="Strony">
        <?php if ($strona > 1): ?><a href="<?= e(url('admin/maile.php?strona=' . ($strona - 1))) ?>" class="font-semibold text-mobiRed">← Nowsze</a><?php else: ?><span></span><?php endif; ?>
        <span class="text-mobiTextMuted">Strona <?= $strona ?> z <?= $stron ?></span>
        <?php if ($strona < $stron): ?><a href="<?= e(url('admin/maile.php?strona=' . ($strona + 1))) ?>" class="font-semibold text-mobiRed">Starsze →</a><?php else: ?><span></span><?php endif; ?>
    </nav>
<?php endif; ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
