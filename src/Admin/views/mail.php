<?php // src/Admin/views/mail.php ?>
<?php $this->layout('layout'); ?>
<header class="kip-pagehead-intro">
  <p class="kip-kicker"><?= $this->e(basename($logPath)) ?> · development only</p>
  <h1>Sent mail</h1>
</header>
<p class="kip-warn" role="note"><strong>These links are live.</strong> A password-reset link here lets whoever follows it set that user's password, and every admin who can open this page can follow it. Keep <code>env</code> on <code>dev</code> only on your own machine.</p>
<?php if ($messages === []): ?>
<?php if ($older): ?>
<p class="kip-empty">The newest message is larger than the <?= $this->e((string) $windowMiB) ?> MiB preview window. Read the log file directly.</p>
<?php else: ?>
<p class="kip-empty">No mail has been sent yet.</p>
<?php endif; ?>
<?php else: ?>
<?php foreach ($messages as $msg): ?>
<article class="kip-mail">
  <h2><?= $this->e($msg['subject'] !== '' ? $msg['subject'] : '(no subject)') ?></h2>
  <p class="kip-kicker">To <?= $this->e($msg['to']) ?> · <?= $this->e($msg['date']) ?></p>
  <pre><?php foreach ($msg['parts'] as [$text, $isLink]): ?><?php if ($isLink): ?><a href="<?= $this->e($text) ?>"><?= $this->e($text) ?></a><?php else: ?><?= $this->e($text) ?><?php endif; ?><?php endforeach; ?></pre>
</article>
<?php endforeach; ?>
<p class="kip-help">Showing the newest <?= $this->e((string) count($messages)) ?><?= $older ? '. Older messages stay in the file.' : '.' ?></p>
<?php endif; ?>
