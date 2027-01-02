<?php
declare(strict_types=1);

if (!function_exists('admin') || !function_exists('adminIsPlain')) {
    http_response_code(404);
    return;
}
$adminTourAccount = admin();
if (!$adminTourAccount || adminIsPlain()) {
    return;
}
$adminTourKey = hash('sha256', (string)($adminTourAccount['id'] ?? $adminTourAccount['account_id']) . ':' . (string)$adminTourAccount['username']);
?>
<dialog class="mc-tour" id="adminTour" data-tour-account="<?=h($adminTourKey)?>" aria-labelledby="adminTourTitle" aria-describedby="adminTourDescription">
    <div class="mc-tour-spotlight" data-tour-spotlight aria-hidden="true"></div>
    <section class="mc-tour-panel" data-tour-panel>
        <div class="mc-tour-toolbar">
            <span class="mc-tour-count" data-tour-count></span>
            <button type="button" class="mc-tour-skip" data-tour-skip>Skip tour</button>
        </div>
        <div class="mc-tour-mark" data-tour-mark aria-hidden="true">
            <span></span><img src="/assets/muchocore-icon.png?v=3" width="72" height="72" alt="">
        </div>
        <div class="mc-tour-copy" aria-live="polite">
            <h2 id="adminTourTitle"></h2>
            <p id="adminTourDescription"></p>
        </div>
        <div class="mc-tour-progress" data-tour-progress aria-hidden="true"></div>
        <div class="mc-tour-controls">
            <button type="button" class="mc-tour-back" data-tour-back>Back</button>
            <button type="button" class="mc-tour-next" data-tour-next>Start tour</button>
        </div>
    </section>
</dialog>
