<?php
declare(strict_types=1);

use MuchoCore\Universe\Catalog;
use MuchoCore\Universe\Publisher;
use MuchoCore\Universe\Registry;

if ((string)(admin()['role'] ?? '') !== 'owner') {
    return;
}
if (!extension_loaded('sodium')) {
    echo '<div class="card">MuchoUniverse requires the sodium PHP extension.</div>';
    return;
}
$fields = static function (string $action): void {
    echo '<input type="hidden" name="csrf" value="'.h(csrf()).'">'
        .'<input type="hidden" name="action" value="'.h($action).'">'
        .'<input type="hidden" name="return" value="universe">';
};
if (!Registry::enabled()) {
    ?>
    <div class="card"><h2>MuchoUniverse</h2>
    <p>Enable the federation directory. Only explicitly approved servers can publish.</p>
    <form method="post"><?php $fields('universe-initialize'); ?><button>Enable MuchoUniverse</button></form>
    </div>
    <?php
    return;
}
try {
    $peers = Registry::peers();
    $active = array_column((new Catalog(Registry::directory()))->search('', 0, time())['servers'], null, 'id');
    $publisher = new Publisher(Registry::directory());
} catch (Throwable $error) {
    error_log('[MuchoUniverse] '.get_class($error));
    echo '<div class="card">Private federation storage is unavailable.</div>';
    return;
}
$key = '';
try { $key = $publisher->publicKey(); } catch (Throwable) {}
$export = $_SESSION['universe_export'] ?? null;
unset($_SESSION['universe_export']);
?>
<div class="card">
<h2>Directory</h2>
<p><?=count($active)?> active / <?=count($peers)?> approved servers</p>
<p><a href="/universe.php" target="_blank" rel="noopener noreferrer">Open public catalog</a></p>
<div class="table"><table>
<thead><tr><th>Server</th><th>Origin</th><th>Status</th><th>Action</th></tr></thead>
<tbody>
<?php foreach ($peers as $peer):
    $id = hash('sha256', base64_decode($peer['public_key'], true));
    $status = isset($active[$id]) ? $active[$id]['level_count'].' public levels' : 'Awaiting fresh snapshot';
?>
<tr><td><?=h($peer['name'])?></td><td><?=h($peer['origin'])?></td><td><?=h($status)?></td>
<td><form method="post"><?php $fields('universe-remove'); ?><input type="hidden" name="key" value="<?=h($peer['public_key'])?>"><button class="gray">Remove</button></form></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<h3>Approve server</h3>
<form method="post"><?php $fields('universe-add'); ?>
<label>Server name <input name="name" maxlength="128" required></label>
<label>HTTPS origin <input name="origin" type="url" placeholder="https://gdps.example.org" maxlength="253" required></label>
<label>Public signing key <input name="key" maxlength="128" required></label>
<p>Verify the operator and their public key before approving.</p>
<button>Approve server</button></form>
</div>
<div class="card">
<h2>Publish this server</h2>
<p>Only public level metadata is shared. Inform creators before publishing.</p>
<?php if ($key === ''): ?>
<form method="post"><?php $fields('universe-key'); ?><button>Generate signing key</button></form>
<?php else: ?>
<label>Public signing key <textarea readonly rows="2"><?=h($key)?></textarea></label>
<p>Send this key to the directory operator for approval.</p>
<form method="post"><?php $fields('universe-prepare'); ?>
<label>Directory HTTPS origin (optional) <input name="hub" type="url" maxlength="253" placeholder="https://directory.example.org"></label>
<button>Prepare signed catalog</button></form>
<?php endif; ?>
<?php if (is_array($export)): ?>
<label>Signed catalog <textarea readonly rows="5"><?=h($export['snapshot'])?></textarea></label>
<?php if (Publisher::validOrigin($export['hub'])): ?>
<form method="post" target="_blank" action="<?=h($export['hub'].'/api/v2/universe.php')?>">
<input type="hidden" name="snapshot" value="<?=h($export['snapshot'])?>">
<button>Publish to <?=h($export['hub'])?></button></form>
<?php endif; ?>
<?php endif; ?>
</div>
<div class="card">
<h2>Import signed catalog</h2>
<form method="post"><?php $fields('universe-import'); ?>
<label>Snapshot from approved server <textarea name="snapshot" rows="5" required></textarea></label>
<button>Import snapshot</button></form>
</div>
