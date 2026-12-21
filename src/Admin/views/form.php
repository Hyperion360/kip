<?php // src/Admin/views/form.php ?>
<?php $this->layout('layout'); ?>
<header class="kip-pagehead-intro">
  <nav class="kip-crumb" aria-label="Breadcrumb">
    <a href="/admin">Tables</a><span aria-hidden="true">/</span>
    <a href="/admin/browse/<?= $this->e($table) ?>"><?= $this->e($table) ?></a><span aria-hidden="true">/</span>
    <span><?= $creating ? 'new row' : 'row ' . $this->e($record['__rid'] ?? '') ?></span>
  </nav>
  <h1><?= $creating ? 'New ' . $this->e($table) . ' row' : 'Edit ' . $this->e($table) . ' row ' . $this->e($record['__rid'] ?? '') ?></h1>
</header>
<?php if (($error ?? null) !== null): ?>
<p class="kip-form-error" id="kip-form-error" role="alert"><?= $this->e(rtrim($error, '.')) ?>. Nothing was saved<?= ($invalidField ?? null) !== null ? '; fix the marked field and save again' : '' ?>.</p>
<?php endif; ?>
<div class="kip-two-col">
  <form class="kip-form" id="kip-row-form" method="post" action="<?= $this->e($action) ?>">
    <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
    <?php foreach ($columns as $c): $name = $c['name']; $value = $record[$name] ?? ''; $required = $c['required'];
      // the field a failed save names: marked, tied to the error, and focused
      $bad = $name === ($invalidField ?? null) ? ' aria-invalid="true" aria-describedby="kip-form-error" autofocus' : ''; ?>
    <?php if ($name === 'password_hash'): ?>
    <label class="kip-field">
      <span class="kip-label"><?= $this->e($name) ?></span>
      <input type="password" name="password_hash" value="" autocomplete="new-password" placeholder="Leave blank to keep the current password"<?= $bad ?>>
      <span class="kip-help">Write-only. The stored hash never reaches the browser; a new value is hashed on save.</span>
    </label>
    <?php elseif (str_starts_with($name, 'is_')): ?>
    <label class="kip-check">
      <input type="checkbox" name="<?= $this->e($name) ?>" value="1"<?= \Kip\Admin\Flag::on($value) ? ' checked' : '' ?>>
      <span class="kip-check-body">
        <span class="kip-label"><?= $this->e($name) ?></span>
        <?php if ($table === 'users' && $name === 'is_admin'): ?>
        <span class="kip-help">Can open this panel. Unchecking your own account locks you out; recover with <code>kip user:create --admin</code>.</span>
        <?php endif; ?>
      </span>
    </label>
    <?php else: ?>
    <label class="kip-field">
      <span class="kip-label"><?= $this->e($name) ?><?php if ($required): ?> <span class="kip-required">· required</span><?php endif; ?></span>
      <?php if (in_array($name, ['body', 'content', 'description', 'notes'], true)): ?>
      <textarea name="<?= $this->e($name) ?>"<?= $required ? ' required' : '' ?><?= $bad ?>><?= $this->e($value) ?></textarea>
      <?php elseif (strtoupper((string) $c['type']) === 'INTEGER'): ?>
      <input type="number" name="<?= $this->e($name) ?>" value="<?= $this->e($value) ?>"<?= $required ? ' required' : '' ?><?= $bad ?>>
      <?php else: ?>
      <input type="text" name="<?= $this->e($name) ?>" value="<?= $this->e($value) ?>"<?= $required ? ' required' : '' ?><?= $bad ?>>
      <?php endif; ?>
      <?php if (isset($foreign[$name])): ?><span class="kip-help">Must match a row in <code><?= $this->e($foreign[$name]) ?></code>.</span><?php endif; ?>
      <?php if (str_ends_with($name, '_at')): ?><span class="kip-help">Kip writes times as ISO 8601, like <code>2026-12-15T14:30:00+00:00</code>.</span><?php endif; ?>
      <?php if ($c['blank'] === "''"): ?><span class="kip-help">Leave blank to save it empty.</span>
      <?php elseif ($c['blank'] !== null): ?><span class="kip-help">Leave blank for the default, <code><?= $this->e($c['blank']) ?></code>.</span><?php endif; ?>
    </label>
    <?php endif; ?>
    <?php endforeach; ?>
  </form>
  <?php if (!$creating): ?>
  <aside class="kip-meta">
    <p class="kip-nav-title">Set by Kip</p>
    <dl>
      <?php if ($fixed === []): ?><dt>rowid</dt><dd><?= $this->e($record['__rid'] ?? '') ?></dd><?php endif; ?>
      <?php foreach ($fixed as $f): ?><dt><?= $this->e($f) ?></dt><dd><?= $this->e($record[$f] ?? '') ?></dd><?php endforeach; ?>
    </dl>
    <p class="kip-help">Primary keys and <code>*_at</code> columns are set once, on create, and cannot be edited here.</p>
    <a class="kip-delete-inline" href="/admin/confirmdelete/<?= $this->e($table) ?>/<?= $this->e($record['__rid'] ?? '') ?>">Delete this row…</a>
  </aside>
  <?php endif; ?>
</div>
<div class="kip-formbar">
  <button class="kip-submit" type="submit" form="kip-row-form"><?= $creating ? 'Create row' : 'Save changes' ?></button>
  <a class="kip-cancel" href="/admin/browse/<?= $this->e($table) ?>">Cancel</a>
  <?php if (!$creating): ?><a class="kip-delete-link" href="/admin/confirmdelete/<?= $this->e($table) ?>/<?= $this->e($record['__rid'] ?? '') ?>">Delete this row…</a><?php endif; ?>
</div>
