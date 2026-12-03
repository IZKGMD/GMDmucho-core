<?php
declare(strict_types=1);

/** Read-only report; the existing player management page owns all mutations. */
function muchoRenderProfileScoreReview(PDO $db, array $input)
{
    if (!function_exists('canPermission') || !canPermission('security.view')) {
        return;
    }
    $raw = $input['review_account'] ?? '';
    $id = (is_string($raw) || is_int($raw))
        ? filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : false;
    $report = null;
    $history = [];
    $account = null;
    $message = '';
    $candidates = [];
    $candidateAvailable = true;
    try {
        $q = $db->query("SELECT e.account_id,a.username,e.level_id,e.score_type,e.status,e.risk_score,e.reasons,e.updated_at
            FROM mucho_score_integrity_events e JOIN accounts a ON a.account_id=e.account_id
            WHERE e.status IN ('suspicious','quarantined') AND e.risk_score>=70
            ORDER BY e.risk_score DESC,e.id DESC LIMIT 25");
        if ($q === false) throw new RuntimeException('Candidate query failed.');
        $candidates = $q->fetchAll(PDO::FETCH_ASSOC);
        $q->closeCursor();
    } catch (Throwable $error) {
        $candidateAvailable = false;
    }
    if ($raw !== '' && $id === false) {
        $message = 'Enter a valid positive account ID.';
    } elseif ($id !== false) {
        try {
            $q = $db->prepare('SELECT account_id,username FROM accounts WHERE account_id=? LIMIT 1');
            $q->execute([$id]);
            $account = $q->fetch(PDO::FETCH_ASSOC);
            $q->closeCursor();
            if (!$account) {
                $message = 'Account not found.';
            } else {
                $report = \MuchoCore\User\ProfileScoreObservation::review($db,(int)$id);
                $q = $db->prepare('SELECT sequence_no,observed_at,kind,previous_stats,submitted_stats
                    FROM mucho_profile_score_observations WHERE account_id=?
                    ORDER BY sequence_no DESC LIMIT 16');
                $q->execute([$id]);
                $history = $q->fetchAll(PDO::FETCH_ASSOC);
                $q->closeCursor();
            }
        } catch (Throwable $error) {
            $report = null;
            $history = [];
            $message = 'Profile review unavailable. Check database migrations and configuration.';
        }
    }
    $labels = ['stars'=>'Stars','moons'=>'Moons','demons'=>'Demons','diamonds'=>'Diamonds',
        'secret_coins'=>'Secret coins','user_coins'=>'User coins'];
    $enabled = \MuchoCore\User\ProfileScoreObservation::enabled();
    ?>
<section class="card" id="profile-score-review">
    <h2>MuchoProtect · Profile review</h2>
    <p class="muted">Read-only evidence for manual review. Unusual growth, missing records and score flags are not proof of cheating.</p>
    <p>Observation: <strong><?= $enabled ? 'Enabled' : 'Disabled' ?></strong>.
        <?= $enabled ? 'Up to 16 changes per account.' : 'Existing history remains readable; new observations are not recorded.' ?></p>
    <form class="search admin-list-search" method="get" action="/admin/" role="search">
        <input type="hidden" name="page" value="securitycenter">
        <?php if (function_exists('adminIsPlain') && adminIsPlain()): ?><input type="hidden" name="ui" value="plain"><?php endif; ?>
        <label>Account ID <input name="review_account" type="number" min="1" step="1" required value="<?=h($id===false?'':(string)$id)?>"></label>
        <button type="submit">Review player</button>
    </form>
    <?php if ($message !== ''): ?><p role="status"><?=h($message)?></p><?php endif; ?>
    <?php if ($report !== null && $account): ?>
        <h3><?=h($account['username'])?> · #<?=h((string)$id)?></h3>
        <p><strong><?= $report['status']==='review' ? 'Manual review suggested' : 'No growth signal in available history' ?></strong>
            · <?=h((string)$report['observations'])?> observations</p>
        <div class="table-wrap">
        <table>
            <thead><tr><th>Statistic</th><th>New high-water growth (10 min)</th><th>Review signal</th></tr></thead>
            <tbody><?php foreach ($labels as $key=>$label): ?>
                <tr><td><?=h($label)?></td><td><?=h((string)($report['new_high_water_growth'][$key]??0))?></td>
                    <td><?=in_array($key,$report['signals'],true)?'Review':'—'?></td></tr>
            <?php endforeach; ?></tbody>
        </table>
        </div>
        <h3>Recent level records</h3>
        <?php $context=$report['completion_context']??[]; if (!empty($context['available'])): ?>
        <p>Classic: <?=h((string)$context['classic_records'])?> · Timely: <?=h((string)$context['timely_records'])?>
            · Platformer: <?=h((string)$context['platformer_records'])?> · Flagged: <?=h((string)$context['flagged_records'])?>
            · Unassessed: <?=h((string)$context['unassessed_records'])?></p>
        <p class="muted"><?=empty($context['complete_sample'])?'Sample truncated. ':''?>Current rating of distinct levels is context, not newly earned rewards.</p>
        <?php else: ?><p>Completion evidence unavailable.</p><?php endif; ?>
        <h3>Recent changes</h3>
        <?php if (!$history): ?><p>No observations yet.</p><?php else: ?>
        <div class="table-wrap"><table><thead><tr><th>Observed</th><th>Type</th><th>Changes</th></tr></thead><tbody>
        <?php foreach ($history as $event):
            $before=json_decode((string)$event['previous_stats'],true);
            $after=json_decode((string)$event['submitted_stats'],true);
            $changes=[];
            if(is_array($before)&&is_array($after)) foreach($labels as $key=>$label) {
                if(isset($before[$key],$after[$key])&&is_int($before[$key])&&is_int($after[$key])) {
                    $changes[]=$label.': '.$before[$key].' → '.$after[$key];
                }
            }
        ?>
            <tr><td><?=h($event['observed_at'])?></td><td><?=h($event['kind'])?></td><td><?=h(implode('; ',$changes))?></td></tr>
        <?php endforeach; ?></tbody></table></div>
        <?php endif; ?>
        <?php if (function_exists('canAdminPage') && canAdminPage('players')): ?>
            <p><a class="btn gray" href="/admin/?page=players&amp;q=<?=h((string)$id)?>&amp;id=<?=h((string)$id)?>">Open player management</a></p>
        <?php endif; ?>
    <?php endif; ?>
    <h3>Flagged level scores</h3>
    <p class="muted">Up to 25 flagged score records, not a list of confirmed cheaters.</p>
    <?php if (!$candidateAvailable): ?><p>Score flags unavailable.</p>
    <?php elseif (!$candidates): ?><p>No flagged records found.</p>
    <?php else: ?>
        <div class="table-wrap"><table><thead><tr><th>Player</th><th>Level</th><th>Type</th><th>Status</th><th>Risk</th><th>Evidence</th></tr></thead><tbody>
        <?php foreach ($candidates as $candidate): ?>
        <tr><td><a href="/admin/?page=securitycenter&amp;review_account=<?=h((string)$candidate['account_id'])?>#profile-score-review"><?=h($candidate['username'])?> (#<?=h((string)$candidate['account_id'])?>)</a></td>
            <td><?=h((string)$candidate['level_id'])?></td><td><?=h($candidate['score_type'])?></td><td><?=h($candidate['status'])?></td><td><?=h((string)$candidate['risk_score'])?> / 100</td>
            <td><?php $reasons=json_decode((string)$candidate['reasons'],true); ?>
            <?=h(is_array($reasons)?implode('; ',array_filter($reasons,'is_string')):'Unavailable')?>
            <br><small><?=h($candidate['updated_at'])?></small></td></tr>
        <?php endforeach; ?></tbody></table></div>
    <?php endif; ?>
</section>
<?php
}
