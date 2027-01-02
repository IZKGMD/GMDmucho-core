<?php
if (!canAdminPage('universe')) return;
$identity = admin();
$instanceKey = hash('sha256', $script . ':' . (string)$identity['account_id'] . ':' . $identity['username']);
?>
<section class="card" id="sharedUniverse" data-universe-instance="<?=h($instanceKey)?>">
    <h2>MuchoUniverse</h2>
    <p>Publish your public level catalog to a trusted directory. No Geode or server-side sodium extension is needed.</p>
    <p>Your private signing key is stored in this browser. Clearing site data or changing browsers requires registering a new public key with the directory.</p>
    <input type="hidden" data-universe-csrf value="<?=h(csrf())?>">
    <p role="status" data-universe-status>Checking browser signing support...</p>
    <div data-universe-controls hidden>
        <button type="button" data-universe-generate>Generate signing key</button>
        <div data-universe-ready hidden>
            <label>Public signing key <textarea data-universe-key readonly rows="2"></textarea></label>
            <p>Send this key and your HTTPS server origin to the directory owner for approval.</p>
            <button type="button" data-universe-export>Prepare signed catalog</button>
            <div data-universe-result hidden>
                <label>Signed catalog <textarea data-universe-snapshot readonly rows="6"></textarea></label>
                <p>Copy this catalog into Import signed catalog in the directory administration within 30 minutes.</p>
                <button type="button" data-universe-copy>Copy signed catalog</button>
            </div>
        </div>
    </div>
</section>
<script src="/assets/php7-universe.js?v=1" defer></script>
