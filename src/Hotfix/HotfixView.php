<?php
declare(strict_types=1);

namespace FleetHub\Hotfix;

require_once dirname(__DIR__) . '/so_helpers.php';

/**
 * Renders the AI hotfix page body (matching reference/hotfix.html) using so_e() and so_icon().
 */
class HotfixView
{
    /**
     * Render a unified diff with line numbers parsed from hunk headers, escaped per line with so_e().
     */
    public static function renderDiff(string $patchDiff, array $files, string $fallbackLang = 'PHP'): string
    {
        if (trim($patchDiff) === '') {
            return '<div class="diag"><p class="dim">No code diff generated.</p></div>';
        }

        $html = '';
        $lines = preg_split('/\r\n|\r|\n/', $patchDiff) ?: [];
        $currentFile = $files[0] ?? 'patch.php';
        $fileHeaderOpen = false;
        $oldLine = 0;

        foreach ($lines as $line) {
            if (str_starts_with($line, '--- a/')) {
                $currentFile = substr($line, 6);
                continue;
            }
            if (str_starts_with($line, '+++ b/')) {
                $currentFile = substr($line, 6);
                $html .= '<div class="diff-file"><span>' . so_e($currentFile) . '</span><span class="faint">' . so_e($fallbackLang) . '</span></div>';
                $fileHeaderOpen = true;
                continue;
            }
            if (!$fileHeaderOpen) {
                $html .= '<div class="diff-file"><span>' . so_e($currentFile) . '</span><span class="faint">' . so_e($fallbackLang) . '</span></div>';
                $fileHeaderOpen = true;
            }

            if (preg_match('/^@@\s+-(\d+)(?:,\d+)?\s+\+(\d+)(?:,\d+)?\s+@@/', $line, $m)) {
                $oldLine = (int)$m[1];
                $html .= '<div class="diff-row hunk"><span></span><span></span><span>' . so_e($line) . '</span></div>';
                continue;
            }

            if ($line === '') {
                $html .= '<div class="diff-row ctx"><span>' . $oldLine . '</span><span> </span><span></span></div>';
                $oldLine++;
                continue;
            }

            $prefix = $line[0];
            $code = substr($line, 1);

            if ($prefix === '-') {
                $html .= '<div class="diff-row del"><span>' . $oldLine . '</span><span>−</span><span>' . so_e($code) . '</span></div>';
                $oldLine++;
            } elseif ($prefix === '+') {
                $html .= '<div class="diff-row add"><span></span><span>+</span><span>' . so_e($code) . '</span></div>';
            } else {
                $ctxText = ($prefix === ' ') ? $code : $line;
                $html .= '<div class="diff-row ctx"><span>' . $oldLine . '</span><span> </span><span>' . so_e($ctxText) . '</span></div>';
                $oldLine++;
            }
        }

        return $html;
    }

    public static function renderPage(
        array $queue,
        ?array $selected,
        array $rolloutRows,
        ?array $plan,
        bool $isAdmin,
        string $csrfToken,
        bool $loadError = false,
        array $openTickets = []
    ): string {
        ob_start();

        if ($loadError) {
            echo '<div class="content"><div class="panel"><div class="diag"><p>Couldn\'t load hotfixes. Check the hub connection, then refresh.</p></div></div></div>';
            return (string)ob_get_clean();
        }

        if (empty($queue) && !$selected) {
            echo '<div class="content"><div class="panel"><div class="diag"><p>No hotfixes yet. Open an error and choose Draft a hotfix.</p><div class="btn-row"><a class="btn btn-primary" href="?page=errors">' . so_icon('bug') . 'View errors</a></div></div></div></div>';
            return (string)ob_get_clean();
        }

        $hf = $selected ?? $queue[0];
        $hfId = (int)$hf['id'];
        $status = (string)($hf['status'] ?? 'needs_review');
        $checks = json_decode((string)($hf['checks_json'] ?? '[]'), true) ?: [];
        $files = json_decode((string)($hf['files_json'] ?? '[]'), true) ?: [];
        $hasFailedCheck = false;
        $passedCount = 0;
        $warnCount = 0;
        foreach ($checks as $c) {
            if (($c['status'] ?? '') === 'fail') $hasFailedCheck = true;
            elseif (($c['status'] ?? '') === 'warn') $warnCount++;
            elseif (($c['status'] ?? '') === 'pass') $passedCount++;
        }

        // Progress steps mapping
        $stepState = match ($status) {
            'drafting' => [1 => 'done', 2 => 'current', 3 => '', 4 => '', 5 => ''],
            'needs_review', 'no_fix', 'failed', 'rejected' => [1 => 'done', 2 => 'done', 3 => 'current', 4 => '', 5 => ''],
            'approved', 'rolling_out' => [1 => 'done', 2 => 'done', 3 => 'done', 4 => 'current', 5 => ''],
            'verifying' => [1 => 'done', 2 => 'done', 3 => 'done', 4 => 'done', 5 => 'current'],
            'shipped', 'rolled_back' => [1 => 'done', 2 => 'done', 3 => 'done', 4 => 'done', 5 => 'done'],
            default => [1 => 'done', 2 => 'done', 3 => 'current', 4 => '', 5 => ''],
        };

        $stepLabels = [1 => 'Incident', 2 => 'Diagnosis', 3 => 'Review patch', 4 => 'Staged rollout', 5 => 'Verify'];
        $needsReviewCount = count(array_filter($queue, static fn($r) => ($r['status'] ?? '') === 'needs_review'));
        $isPolling = in_array($status, ['drafting', 'rolling_out', 'verifying'], true);
        ?>
        <div class="content" id="hf-poll-root" data-poll-hotfix-id="<?= $hfId ?>" data-poll-status="<?= so_e($status) ?>">
          <ol class="steps" aria-label="Hotfix progress">
            <?php foreach ($stepLabels as $idx => $lbl):
              $cls = $stepState[$idx] === 'done' ? 'is-done' : ($stepState[$idx] === 'current' ? 'is-current' : '');
              $badge = $stepState[$idx] === 'done' ? '✓' : (string)$idx;
            ?>
              <li class="<?= $cls ?>"><span class="n"><?= $badge ?></span><?= so_e($lbl) ?></li>
            <?php endforeach; ?>
          </ol>

          <div class="hf">
            <div class="hf-main">
              <!-- Diagnosis -->
              <section class="panel" aria-labelledby="hf-d">
                <div class="panel-head">
                  <h2 id="hf-d">Diagnosis</h2>
                  <?= so_status_pill(in_array($status, ['shipped'], true) ? 'healthy' : (in_array($status, ['failed', 'rolled_back', 'rejected'], true) ? 'critical' : 'warning'), $status) ?>
                </div>
                <div class="diag">
                  <div>
                    <strong><?= so_e($hf['error_message'] ?? 'Incident #' . (int)$hf['error_id']) ?></strong>
                    <div class="cell-sub" style="margin-top:4px;">
                      <?= so_e($hf['client_name'] ?? '') ?> · <?= so_e($hf['product_name'] ?? '') ?> v<?= so_e($hf['base_version'] ?? '1.0.0') ?>
                      <?= !empty($hf['file_path']) ? ' · ' . so_e($hf['file_path']) . ':' . (int)($hf['line_number'] ?? 0) : '' ?>
                      · <?= (int)($hf['occurrences'] ?? 1) ?> events
                    </div>
                  </div>
                  <p><?= so_e($hf['diagnosis'] ?: ($status === 'drafting' ? 'AI is analyzing the redacted stack trace and source window…' : 'No diagnosis available.')) ?></p>
                  <div class="conf">
                    <span>Model confidence</span>
                    <div class="meter"><i style="--v:<?= (int)($hf['confidence'] ?? 0) ?>%"></i></div>
                    <span class="num"><?= (int)($hf['confidence'] ?? 0) ?>%</span>
                    <?php if (!empty($hf['model'])): ?>
                      <span class="faint">· <?= so_e($hf['model']) ?></span>
                    <?php endif; ?>
                  </div>
                </div>
              </section>

              <!-- Proposed patch -->
              <section class="panel" aria-labelledby="hf-p">
                <div class="panel-head">
                  <h2 id="hf-p">Proposed patch</h2>
                  <small><?= count($files) ?> file<?= count($files) === 1 ? '' : 's' ?> · +<?= (int)($hf['lines_added'] ?? 0) ?> −<?= (int)($hf['lines_removed'] ?? 0) ?></small>
                </div>
                <div class="diff" role="region" aria-label="Patch diff" tabindex="0">
                  <?= self::renderDiff((string)($hf['patch_diff'] ?? ''), $files) ?>
                </div>
              </section>

              <!-- Safety checks -->
              <section class="panel" aria-labelledby="hf-c">
                <div class="panel-head">
                  <h2 id="hf-c">Safety checks</h2>
                  <small><?= $passedCount ?> passed<?= $warnCount > 0 ? ", {$warnCount} needs review" : '' ?><?= $hasFailedCheck ? ', failed check present' : '' ?></small>
                </div>
                <ul class="checks">
                  <?php if (empty($checks)): ?>
                    <li><span class="ic-warn"><?= so_icon('clock') ?></span><span>Checks pending<span class="sub">Waiting for draft completion</span></span><span class="dim nowrap">—</span></li>
                  <?php else: ?>
                    <?php foreach ($checks as $chk):
                      $cSt = $chk['status'] ?? 'warn';
                      $icCls = $cSt === 'pass' ? 'ic-ok' : ($cSt === 'fail' ? 'ic-fail' : 'ic-warn');
                      $icName = $cSt === 'pass' ? 'circle-check' : ($cSt === 'fail' ? 'circle-x' : 'triangle-alert');
                    ?>
                      <li>
                        <span class="<?= $icCls ?>"><?= so_icon($icName) ?></span>
                        <span><?= so_e($chk['name'] ?? '') ?><span class="sub"><?= so_e($chk['detail'] ?? '') ?></span></span>
                        <span class="dim nowrap"><?= so_e($chk['duration'] ?? ($cSt === 'warn' ? 'Review' : '')) ?></span>
                      </li>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </ul>
              </section>

              <!-- Live Process Monitor & Activity Log -->
              <?php
                $activityLog = json_decode((string)($hf['activity_log_json'] ?? '[]'), true);
                if (!is_array($activityLog)) {
                    $activityLog = [];
                }
                $currentStep = (string)($hf['current_step'] ?? $status);
              ?>
              <section class="panel" id="hf-monitor" aria-labelledby="hf-m">
                <div class="panel-head">
                  <h2 id="hf-m">Process monitor &amp; activity log</h2>
                  <small>Step: <span class="mono" id="hf-monitor-step"><?= so_e($currentStep) ?></span></small>
                </div>
                <ul class="checks" id="hf-monitor-list">
                  <?php if (empty($activityLog)): ?>
                    <li><span class="ic-warn"><?= so_icon('terminal') ?></span><span>No activity logged yet<span class="sub">Click Regenerate Patch to run a fresh pass with live step tracking.</span></span><span class="dim nowrap">—</span></li>
                  <?php else: ?>
                    <?php foreach (array_reverse($activityLog) as $entry):
                      $lvl = (string)($entry['level'] ?? 'info');
                      $icCls = $lvl === 'ok' ? 'ic-ok' : ($lvl === 'error' ? 'ic-fail' : 'ic-warn');
                      $icName = $lvl === 'ok' ? 'circle-check' : ($lvl === 'error' ? 'circle-x' : 'terminal');
                    ?>
                      <li>
                        <span class="<?= $icCls ?>"><?= so_icon($icName) ?></span>
                        <span><strong><?= so_e((string)($entry['step'] ?? 'step')) ?></strong><span class="sub"><?= so_e((string)($entry['message'] ?? '')) ?></span></span>
                        <span class="dim nowrap mono"><?= so_e(substr((string)($entry['ts'] ?? ''), 11, 8)) ?></span>
                      </li>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </ul>
              </section>
            </div>

            <aside class="hf-side">
              <!-- Staged rollout -->
              <section class="panel" aria-labelledby="hf-r">
                <div class="panel-head">
                  <h2 id="hf-r">Staged rollout</h2>
                  <?php
                  $totalWaveCount = !empty($rolloutRows)
                      ? count($rolloutRows)
                      : ($plan ? (count($plan['canary']) + count($plan['wave1']) + count($plan['wave2'])) : 1);
                  ?>
                  <small><?= (int)$totalWaveCount ?> system<?= $totalWaveCount === 1 ? '' : 's' ?></small>
                </div>
                <ol class="rollout">
                  <?php if (!empty($rolloutRows)): ?>
                    <?php foreach ($rolloutRows as $rr):
                      $dotCls = match ($rr['state']) {
                          'verified' => 'dot-ok',
                          'failed', 'reverted' => 'dot-dead',
                          'delivered', 'applied' => 'dot-accent',
                          default => 'dot-warn',
                      };
                    ?>
                      <li>
                        <span class="dot <?= $dotCls ?>"></span>
                        <span><strong><?= so_e(ucfirst($rr['wave'])) ?></strong> · <?= so_e($rr['client_name']) ?><span class="sub"><?= so_e($rr['note'] ?? '') ?></span></span>
                        <span class="dim nowrap"><?= so_e($rr['state']) ?></span>
                      </li>
                    <?php endforeach; ?>
                  <?php elseif ($plan): ?>
                    <li><span class="dot dot-accent"></span><span><strong>Canary</strong> · <?= so_e($hf['client_name'] ?? 'Origin') ?><span class="sub">1 system, watch for 15 minutes</span></span><span class="dim nowrap">Next</span></li>
                    <li><span class="dot dot-dead"></span><span><strong>Wave 1</strong> · 25% on v<?= so_e($hf['base_version']) ?><span class="sub"><?= count($plan['wave1']) ?> system(s)</span></span><span class="dim nowrap">After canary</span></li>
                    <li><span class="dot dot-dead"></span><span><strong>Wave 2</strong> · Remaining on v<?= so_e($hf['base_version']) ?><span class="sub"><?= count($plan['wave2']) ?> system(s)</span></span><span class="dim nowrap">After wave 1</span></li>
                  <?php endif; ?>
                </ol>
                <?php if ($plan && !empty($plan['excluded'])): ?>
                  <div class="panel-foot dim">Excluded (different version): <?= count($plan['excluded']) ?> system(s).</div>
                <?php endif; ?>
                <div class="panel-foot dim">Rollout stops on its own if a canary system sends new errors or misses a heartbeat, and reverts to v<?= so_e($hf['base_version'] ?? '1.0.0') ?>.</div>
              </section>

              <!-- Your decision -->
              <section class="panel" aria-labelledby="hf-a">
                <div class="panel-head"><h2 id="hf-a">Your decision</h2></div>
                <div class="approve">
                  <div class="alert alert-info">
                    <?= so_icon('shield-check') ?>
                    <div>Nothing is pushed until you approve. The patch is a signed package, reviewed by you, never applied by the AI directly.</div>
                  </div>
                  <?php if ($isAdmin && $status === 'needs_review'): ?>
                    <?php if ($hasFailedCheck): ?>
                      <div class="alert alert-danger" style="margin-bottom:8px;">
                        <?= so_icon('triangle-alert') ?>
                        <div>One or more safety checks failed. Approval is locked until you regenerate a clean patch or reject this incident.</div>
                      </div>
                    <?php endif; ?>
                    <form method="post" action="dashboard.php?page=hotfix&id=<?= $hfId ?>" class="stack" style="gap:10px">
                      <input type="hidden" name="action" value="hotfix_approve">
                      <input type="hidden" name="hotfix_id" value="<?= $hfId ?>">
                      <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                      <input type="hidden" name="confirm" value="true">
                      <label class="check"><input type="checkbox" id="hf-confirm" name="confirm_check" value="1" required> I reviewed the diff and the safety checks</label>
                      <div class="field">
                        <label for="hf-note">Note for the audit log</label>
                        <textarea class="textarea" id="hf-note" name="note" placeholder="Why this is safe to ship" required></textarea>
                      </div>
                      <button type="submit" id="hf-approve-btn" class="btn btn-primary" <?= $hasFailedCheck ? 'disabled data-blocked="1"' : '' ?>><?= so_icon('upload') ?>Approve Patch (Proceed to Stage Rollout)</button>
                      <?php if (!$hasFailedCheck): ?>
                        <div class="cell-sub">Check the confirmation box and enter an audit note before approving.</div>
                      <?php endif; ?>
                    </form>
                    <form method="post" action="dashboard.php?page=hotfix&id=<?= $hfId ?>">
                      <input type="hidden" name="action" value="hotfix_redraft">
                      <input type="hidden" name="hotfix_id" value="<?= $hfId ?>">
                      <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                      <button type="submit" class="btn"><?= so_icon('refresh-cw') ?>Regenerate Patch</button>
                    </form>
                    <form method="post" action="dashboard.php?page=hotfix&id=<?= $hfId ?>">
                      <input type="hidden" name="action" value="hotfix_reject">
                      <input type="hidden" name="hotfix_id" value="<?= $hfId ?>">
                      <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                      <button type="submit" class="btn btn-ghost">Reject / Close</button>
                    </form>
                  <?php elseif ($isAdmin && in_array($status, ['approved', 'rolling_out', 'verifying'], true)): ?>
                    <?php
                      $hasUnverifiedRows = empty($rolloutRows);
                      foreach ($rolloutRows as $rCheck) {
                          if (($rCheck['state'] ?? '') !== 'verified') {
                              $hasUnverifiedRows = true;
                              break;
                          }
                      }
                    ?>
                    <p class="dim" style="margin-bottom:8px;">
                      <?= $status === 'verifying'
                          ? '<strong>Stage 5 — Verify:</strong> Active wave passed checks. Verify the next wave or finish shipping.'
                          : '<strong>Stage 4 — Staged rollout:</strong> Run verification on the active wave to unlock Stage 5 and ship.' ?>
                    </p>
                    <?php if ($hasUnverifiedRows): ?>
                      <form method="post" action="dashboard.php?page=hotfix&id=<?= $hfId ?>">
                        <input type="hidden" name="action" value="hotfix_verify">
                        <input type="hidden" name="hotfix_id" value="<?= $hfId ?>">
                        <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                        <button type="submit" class="btn btn-primary"><?= so_icon('circle-check') ?>Verify Active Wave &amp; Advance</button>
                      </form>
                    <?php endif; ?>
                    <form method="post" action="dashboard.php?page=hotfix&id=<?= $hfId ?>">
                      <input type="hidden" name="action" value="hotfix_advance">
                      <input type="hidden" name="hotfix_id" value="<?= $hfId ?>">
                      <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                      <button type="submit" class="btn <?= $hasUnverifiedRows ? '' : 'btn-primary' ?>"><?= so_icon('arrow-up-right') ?>Advance wave</button>
                    </form>
                    <form method="post" action="dashboard.php?page=hotfix&id=<?= $hfId ?>">
                      <input type="hidden" name="action" value="hotfix_rollback">
                      <input type="hidden" name="hotfix_id" value="<?= $hfId ?>">
                      <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                      <input type="hidden" name="note" value="Manual rollback triggered from console">
                      <button type="submit" class="btn btn-danger"><?= so_icon('rotate-cw') ?>Roll back rollout</button>
                    </form>
                  <?php elseif ($isAdmin && in_array($status, ['drafting', 'failed', 'no_fix'], true)): ?>
                    <p class="dim" style="margin-bottom:8px;">Current state: <strong><?= so_e($status) ?></strong>. <?= $status === 'drafting' ? 'If drafting stalled, you can trigger a fresh pass now.' : 'You can regenerate a new patch or close this incident.' ?></p>
                    <form method="post" action="dashboard.php?page=hotfix&id=<?= $hfId ?>">
                      <input type="hidden" name="action" value="hotfix_redraft">
                      <input type="hidden" name="hotfix_id" value="<?= $hfId ?>">
                      <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                      <button type="submit" class="btn btn-primary"><?= so_icon('refresh-cw') ?>Retry / Regenerate Patch</button>
                    </form>
                    <form method="post" action="dashboard.php?page=hotfix&id=<?= $hfId ?>">
                      <input type="hidden" name="action" value="hotfix_reset">
                      <input type="hidden" name="hotfix_id" value="<?= $hfId ?>">
                      <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                      <button type="submit" class="btn"><?= so_icon('rotate-cw') ?>Force Reset Stage</button>
                    </form>
                    <form method="post" action="dashboard.php?page=hotfix&id=<?= $hfId ?>">
                      <input type="hidden" name="action" value="hotfix_reject">
                      <input type="hidden" name="hotfix_id" value="<?= $hfId ?>">
                      <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                      <button type="submit" class="btn btn-ghost">Reject / Close</button>
                    </form>
                  <?php else: ?>
                    <p class="dim">Current state: <strong><?= so_e($status) ?></strong><?= !$isAdmin ? ' (administrator required for actions)' : '' ?>.</p>
                  <?php endif; ?>
                </div>
              </section>
            </aside>
          </div>

          <!-- Hotfix queue -->
          <section class="panel" aria-labelledby="hf-q">
            <div class="panel-head">
              <h2 id="hf-q">Hotfix queue</h2>
              <small><?= $needsReviewCount ?> awaiting you</small>
            </div>
            <div class="table-wrap">
              <table class="table" style="min-width:640px">
                <thead>
                  <tr>
                    <th scope="col">Incident</th>
                    <th scope="col">Source</th>
                    <th scope="col">System</th>
                    <th scope="col">State</th>
                    <th scope="col" class="num">Confidence</th>
                    <th scope="col" class="num">Drafted</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($queue as $qRow):
                    $qSt = (string)($qRow['status'] ?? 'needs_review');
                    $qPill = match ($qSt) {
                        'shipped' => 'pill-ok',
                        'needs_review', 'rolling_out', 'verifying' => 'pill-warn',
                        default => 'pill-dead',
                    };
                    $isTicket = !empty($qRow['ticket_id']);
                  ?>
                    <tr class="<?= $qSt === 'needs_review' ? 'row-crit' : '' ?>">
                      <td><a href="?page=hotfix&id=<?= (int)$qRow['id'] ?>"><strong><?= so_e($qRow['error_message'] ?? 'Incident #' . (int)$qRow['error_id']) ?></strong></a></td>
                      <td><span class="pill <?= $isTicket ? 'pill-info' : 'pill-warn' ?>"><?= $isTicket ? 'Support Ticket' : 'Error' ?></span></td>
                      <td class="dim"><?= so_e($qRow['client_name'] ?? '') ?></td>
                      <td><span class="pill <?= $qPill ?>"><?= so_e(str_replace('_', ' ', $qSt)) ?></span></td>
                      <td class="num"><?= !empty($qRow['confidence']) ? (int)$qRow['confidence'] . '%' : '—' ?></td>
                      <td class="num dim nowrap"><?= so_e(substr((string)($qRow['created_at'] ?? ''), 5, 11)) ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </section>

          <?php if (!empty($openTickets)): ?>
          <!-- Support Tickets Ready for Hotfix Dispatch -->
          <section class="panel" aria-labelledby="hf-tk">
            <div class="panel-head">
              <h2 id="hf-tk">Open support tickets</h2>
              <small><?= count($openTickets) ?> ready for AI hotfix</small>
            </div>
            <div class="table-wrap">
              <table class="table" style="min-width:640px">
                <thead>
                  <tr>
                    <th scope="col">Ticket</th>
                    <th scope="col">System</th>
                    <th scope="col">Priority</th>
                    <th scope="col">Status</th>
                    <th scope="col" class="col-actions"><span class="sr-only">Actions</span></th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($openTickets as $tk):
                    $tkPr = strtolower((string)($tk['priority'] ?? 'medium'));
                    $tkPrCls = in_array($tkPr, ['urgent', 'critical'], true) ? 'pill-crit' : ($tkPr === 'high' ? 'pill-warn' : 'pill-info');
                  ?>
                    <tr>
                      <td>
                        <div class="cell-main">
                          <strong><?= so_e((string)($tk['subject'] ?? 'Ticket')) ?></strong>
                          <span class="cell-sub"><?= so_e((string)($tk['ticket_reference'] ?? '')) ?> · <?= so_e((string)($tk['requester_name'] ?? '')) ?></span>
                        </div>
                      </td>
                      <td class="dim"><?= so_e((string)($tk['client_name'] ?? '')) ?></td>
                      <td><span class="pill <?= $tkPrCls ?>"><?= so_e($tkPr) ?></span></td>
                      <td><span class="pill pill-info"><?= so_e((string)($tk['status'] ?? 'open')) ?></span></td>
                      <td class="col-actions">
                        <?php if ($isAdmin): ?>
                          <form method="post" action="dashboard.php?page=hotfix" class="inline">
                            <input type="hidden" name="action" value="hotfix_draft_ticket">
                            <input type="hidden" name="ticket_id" value="<?= (int)$tk['id'] ?>">
                            <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                            <button type="submit" class="btn btn-sm btn-primary"><?= so_icon('cpu') ?>Draft Hotfix from Ticket</button>
                          </form>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </section>
          <?php endif; ?>
        </div>
        <?php
        return (string)ob_get_clean();
    }
}
