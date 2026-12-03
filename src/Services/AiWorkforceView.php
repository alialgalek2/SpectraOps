<?php
declare(strict_types=1);

namespace FleetHub\Services;

require_once dirname(__DIR__) . '/so_helpers.php';

/**
 * Renders the 4 Phase 1 AI Workforce Control Plane screens inside SpectraOps
 * using the existing dark navy/cyan/emerald design system and so_e() escaping.
 */
class AiWorkforceView
{
    public static function renderBriefing(array $briefings, ?array $selected, string $selectedDate, bool $isAdmin, string $csrfToken): string
    {
        ob_start();
        $cameIn = $selected ? (json_decode((string)$selected['what_came_in'], true) ?: []) : [];
        $wentOut = $selected ? (json_decode((string)$selected['what_went_out'], true) ?: []) : [];
        $needsYes = $selected ? (json_decode((string)$selected['needs_your_yes'], true) ?: []) : [];
        ?>
        <div class="toolbar">
          <form method="get" action="dashboard.php" class="btn-row">
            <input type="hidden" name="page" value="ai_briefing">
            <label for="bf-date" class="sr-only">Briefing Date</label>
            <select class="select" id="bf-date" name="date">
              <?php if (empty($briefings)): ?>
                <option value="<?= so_e($selectedDate) ?>"><?= so_e($selectedDate) ?></option>
              <?php else: ?>
                <?php foreach ($briefings as $bf): ?>
                  <option value="<?= so_e($bf['briefing_date']) ?>" <?= $bf['briefing_date'] === $selectedDate ? 'selected' : '' ?>><?= so_e($bf['briefing_date']) ?></option>
                <?php endforeach; ?>
              <?php endif; ?>
            </select>
            <button type="submit" class="btn">Load date</button>
          </form>
          <span class="toolbar-spacer"></span>
          <?php if ($isAdmin): ?>
            <form method="post" action="dashboard.php?page=ai_briefing" class="inline">
              <input type="hidden" name="action" value="ai_trigger_briefing">
              <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
              <button type="submit" class="btn btn-primary"><?= so_icon('cpu') ?>Generate Briefing Now</button>
            </form>
          <?php endif; ?>
        </div>

        <div class="content">
          <?php if (!$selected): ?>
            <section class="panel">
              <div class="diag">
                <p>No executive briefing compiled for <strong><?= so_e($selectedDate) ?></strong> yet. Click <strong>Generate Briefing Now</strong> to queue the Morning Reporter agent.</p>
              </div>
            </section>
          <?php else: ?>
            <div class="grid-auto">
              <section class="panel">
                <div class="panel-head"><h2>What Came In</h2><span class="pill pill-ok"><?= count($cameIn) ?></span></div>
                <div class="panel-body">
                  <?php if (empty($cameIn)): ?>
                    <p class="dim">No incoming items recorded.</p>
                  <?php else: ?>
                    <ul class="checks">
                      <?php foreach ($cameIn as $item): ?>
                        <li><span class="ic-ok"><?= so_icon('arrow-up-right') ?></span><span><?= so_e((string)$item) ?></span><span></span></li>
                      <?php endforeach; ?>
                    </ul>
                  <?php endif; ?>
                </div>
              </section>

              <section class="panel">
                <div class="panel-head"><h2>What Went Out</h2><span class="pill pill-ok"><?= count($wentOut) ?></span></div>
                <div class="panel-body">
                  <?php if (empty($wentOut)): ?>
                    <p class="dim">No outbound actions recorded.</p>
                  <?php else: ?>
                    <ul class="checks">
                      <?php foreach ($wentOut as $item): ?>
                        <li><span class="ic-ok"><?= so_icon('circle-check') ?></span><span><?= so_e((string)$item) ?></span><span></span></li>
                      <?php endforeach; ?>
                    </ul>
                  <?php endif; ?>
                </div>
              </section>

              <section class="panel">
                <div class="panel-head"><h2>What Needs Your Yes</h2><a class="btn btn-sm" href="?page=ai_approvals">Open Inbox</a></div>
                <div class="panel-body">
                  <?php if (empty($needsYes)): ?>
                    <p class="dim">No pending approvals.</p>
                  <?php else: ?>
                    <ul class="checks">
                      <?php foreach ($needsYes as $item): ?>
                        <li><span class="ic-warn"><?= so_icon('triangle-alert') ?></span><span><?= so_e((string)$item) ?></span><span></span></li>
                      <?php endforeach; ?>
                    </ul>
                  <?php endif; ?>
                </div>
              </section>
            </div>

            <section class="panel">
              <div class="panel-head"><h2>Executive Notes (<?= so_e($selected['briefing_date']) ?>)</h2></div>
              <div class="panel-body">
                <pre class="codeblock"><?= so_e((string)$selected['raw_markdown']) ?></pre>
              </div>
            </section>
          <?php endif; ?>
        </div>
        <?php
        return (string)ob_get_clean();
    }

    public static function renderApprovals(array $approvals, ?array $selected, bool $isAdmin, string $csrfToken): string
    {
        ob_start();
        $active = $selected ?? ($approvals[0] ?? null);
        ?>
        <div class="content">
          <?php if (empty($approvals)): ?>
            <section class="panel">
              <div class="diag">
                <p>No pending AI approvals. All incoming leads and quotations have been reviewed.</p>
              </div>
            </section>
          <?php else: ?>
            <div class="hf">
              <!-- Left Panel: Pending Queue -->
              <section class="panel">
                <div class="panel-head"><h2>Pending Approvals</h2><small><?= count($approvals) ?> awaiting review</small></div>
                <ul class="rollout">
                  <?php foreach ($approvals as $app):
                    $isCur = $active && (int)$active['id'] === (int)$app['id'];
                    $risk = strtolower((string)($app['risk_level'] ?? 'medium'));
                    $rPill = $risk === 'high' ? 'pill-crit' : ($risk === 'low' ? 'pill-ok' : 'pill-warn');
                  ?>
                    <li style="<?= $isCur ? 'background:var(--panel-2);' : '' ?>">
                      <span class="dot <?= $risk === 'high' ? 'dot-crit' : ($risk === 'low' ? 'dot-ok' : 'dot-warn') ?>"></span>
                      <span>
                        <a href="?page=ai_approvals&approval_id=<?= (int)$app['id'] ?>"><strong><?= so_e($app['subject_summary']) ?></strong></a>
                        <span class="sub">
                          <span class="tag"><?= so_e($app['agent_name'] ?? 'Groq') ?></span>
                          <?= so_e($app['recipient_info'] ?? 'No recipient') ?> · <?= so_e(substr((string)$app['created_at'], 5, 11)) ?>
                        </span>
                      </span>
                      <span class="pill <?= $rPill ?>"><?= so_e($risk) ?></span>
                    </li>
                  <?php endforeach; ?>
                </ul>
              </section>

              <!-- Right Panel: Context + Editable Draft -->
              <aside class="hf-side">
                <?php if ($active):
                  $inPayload = json_decode((string)($active['input_payload'] ?? ($active['task_payload'] ?? '{}')), true) ?: [];
                  $outPayload = json_decode((string)($active['task_output'] ?? '{}'), true) ?: [];
                  $draftVal = (string)($active['edited_content'] !== null && $active['edited_content'] !== '' ? $active['edited_content'] : $active['draft_content']);
                  $actType = (string)($active['action_type'] ?? 'send_email');
                ?>
                  <section class="panel">
                    <div class="panel-head">
                      <h2><?= so_e($active['subject_summary']) ?></h2>
                      <div class="btn-row">
                        <?php if ($isAdmin && ($active['agent_slug'] ?? '') === 'proposal-writer' && ($active['decision'] ?? '') === 'approved'): ?>
                          <form method="post" action="dashboard.php?page=ai_approvals&approval_id=<?= (int)$active['id'] ?>" class="inline">
                            <input type="hidden" name="action" value="ai_convert_to_invoice">
                            <input type="hidden" name="approval_id" value="<?= (int)$active['id'] ?>">
                            <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                            <button type="submit" class="btn btn-sm btn-primary"><?= so_icon('file-text') ?>Convert to Invoice</button>
                          </form>
                        <?php endif; ?>
                        <button type="button" class="btn btn-sm" data-rtl-toggle="#ai-draft-edit">RTL / LTR</button>
                      </div>
                    </div>
                    <div class="diag">
                      <?php if ($actType === 'verify_payment'):
                        $sData = is_array($outPayload['structured_data'] ?? null) ? $outPayload['structured_data'] : [];
                        $invTot = (float)($inPayload['invoice_total'] ?? 0);
                        $invPaid = (float)($inPayload['invoice_amount_paid'] ?? 0);
                        $invBal = max(0, $invTot - $invPaid);
                      ?>
                        <div class="alert <?= !empty($inPayload['is_duplicate_ref']) ? 'alert-danger' : 'alert-info' ?>" style="margin-bottom:10px;">
                          <div>
                            <strong>Payment Receipt Verification (<?= so_e(strtoupper((string)($inPayload['payment_channel'] ?? 'bankak'))) ?>)</strong>
                            <div class="dim" style="margin-top:4px;">
                              Ref: <span class="mono"><?= so_e($inPayload['transaction_ref'] ?? '—') ?></span>
                              · Claimed: <strong><?= so_e(number_format((float)($inPayload['amount_claimed'] ?? 0), 2) . ' ' . ($inPayload['currency'] ?? 'SDG')) ?></strong>
                              · Invoice Balance: <strong><?= so_e(number_format($invBal, 2) . ' ' . ($inPayload['invoice_currency'] ?? 'SDG')) ?></strong>
                              <?php if (isset($sData['confidence_score'])): ?> · Confidence: <strong><?= so_e((string)$sData['confidence_score']) ?>%</strong><?php endif; ?>
                            </div>
                            <?php if (!empty($inPayload['is_duplicate_ref'])): ?>
                              <div style="margin-top:4px;font-weight:600;">WARNING: Duplicate transaction reference detected!</div>
                            <?php endif; ?>
                          </div>
                        </div>
                      <?php elseif ($actType === 'send_ticket_reply'):
                        $sData = is_array($outPayload['structured_data'] ?? null) ? $outPayload['structured_data'] : [];
                      ?>
                        <div class="btn-row" style="margin-bottom:10px;">
                          <span class="tag"><?= so_e($inPayload['product'] ?? ($sData['product'] ?? 'Support')) ?></span>
                          <?php if (!empty($sData['urgency'])): ?><span class="pill pill-warn">Urgency: <?= so_e($sData['urgency']) ?></span><?php endif; ?>
                          <?php if (!empty($sData['category'])): ?><span class="pill"><?= so_e($sData['category']) ?></span><?php endif; ?>
                        </div>
                      <?php endif; ?>

                      <div>
                        <div class="section-label">Original Context</div>
                        <dl class="kv">
                          <dt>Customer</dt><dd><?= so_e($inPayload['name'] ?? ($inPayload['client_name'] ?? ($inPayload['sender_name'] ?? '—'))) ?></dd>
                          <dt>Email / Phone</dt><dd class="mono"><?= so_e(($inPayload['email'] ?? ($inPayload['client_email'] ?? '')) . ' ' . ($inPayload['phone'] ?? ($inPayload['client_phone'] ?? ''))) ?></dd>
                          <dt>Language / Source</dt><dd><?= so_e(strtoupper((string)($inPayload['language'] ?? 'en')) . ' · ' . ($active['task_source'] ?? ($inPayload['inquiry_type'] ?? 'general'))) ?></dd>
                        </dl>
                        <?php if (!empty($inPayload['message']) || !empty($inPayload['description'])): ?>
                          <pre class="codeblock" style="margin-top:8px;"><?= so_e((string)($inPayload['message'] ?? $inPayload['description'])) ?></pre>
                        <?php endif; ?>
                      </div>

                      <?php if ($isAdmin): ?>
                        <form method="post" action="dashboard.php?page=ai_approvals&approval_id=<?= (int)$active['id'] ?>" class="stack" style="gap:10px;">
                          <input type="hidden" name="action" value="ai_decide_approval">
                          <input type="hidden" name="approval_id" value="<?= (int)$active['id'] ?>">
                          <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                          <div class="field">
                            <label for="ai-draft-edit">Editable Draft</label>
                            <textarea class="textarea" id="ai-draft-edit" name="edited_content" rows="10"><?= so_e($draftVal) ?></textarea>
                          </div>
                          <div class="btn-row">
                            <button type="submit" name="decision" value="approved" class="btn btn-primary"><?= so_icon('circle-check') ?>Approve &amp; Dispatch</button>
                            <button type="submit" name="decision" value="rejected" class="btn btn-danger"><?= so_icon('ban') ?>Reject</button>
                          </div>
                        </form>
                      <?php else: ?>
                        <pre class="codeblock"><?= so_e($draftVal) ?></pre>
                      <?php endif; ?>
                    </div>
                  </section>
                <?php endif; ?>
              </aside>
            </div>
          <?php endif; ?>
        </div>
        <?php
        return (string)ob_get_clean();
    }

    public static function renderAgents(array $agents, bool $isAdmin, string $csrfToken): string
    {
        ob_start();
        ?>
        <div class="content">
          <section class="panel">
            <div class="panel-head"><h2>Groq Agent Roster &amp; Kill-Switch</h2><small><?= count($agents) ?> agents</small></div>
            <div class="table-wrap">
              <table class="table" style="min-width:820px;">
                <thead>
                  <tr>
                    <th scope="col">Agent</th>
                    <th scope="col">Dept</th>
                    <th scope="col">Groq Model</th>
                    <th scope="col">Heartbeat</th>
                    <th scope="col">Daily Token Usage</th>
                    <th scope="col">Approval</th>
                    <th scope="col">Status</th>
                    <th scope="col" class="col-actions"><span class="sr-only">Actions</span></th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($agents as $ag):
                    $hb = (string)($ag['last_heartbeat_at'] ?? '');
                    $hbAlive = $hb !== '' && (time() - strtotime($hb)) <= 120;
                    $used = (int)($ag['today_tokens'] ?? 0);
                    $limit = max(1, (int)$ag['daily_token_limit']);
                    $pct = min(100, (int)round(($used / $limit) * 100));
                    $isActive = ($ag['status'] ?? 'active') === 'active';
                    $editJson = so_json_attr([
                        'id'                => (int)$ag['id'],
                        'name'              => $ag['name'],
                        'model'             => $ag['model'],
                        'daily_token_limit' => (int)$ag['daily_token_limit'],
                        'requires_approval' => (int)$ag['requires_approval'],
                        'system_prompt'     => $ag['system_prompt'],
                    ]);
                  ?>
                    <tr>
                      <td>
                        <div class="cell-main">
                          <strong><?= so_e($ag['name']) ?></strong>
                          <span class="cell-sub"><?= so_e($ag['role_description']) ?></span>
                        </div>
                      </td>
                      <td><span class="tag"><?= so_e($ag['department']) ?></span></td>
                      <td class="mono"><?= so_e($ag['model']) ?></td>
                      <td>
                        <span class="dot <?= $hbAlive ? 'dot-ok' : 'dot-dead' ?>"></span>
                        <span class="dim"><?= $hb !== '' ? so_e(substr($hb, 11, 8)) : 'Offline' ?></span>
                      </td>
                      <td style="min-width:160px;">
                        <div class="meter-head" style="font-size:11px;"><span><?= so_fmt_int($used) ?> / <?= so_fmt_int($limit) ?></span><span><?= $pct ?>%</span></div>
                        <div class="meter"><i class="<?= $pct >= 90 ? 'is-crit' : ($pct >= 70 ? 'is-warn' : '') ?>" style="--v:<?= $pct ?>%"></i></div>
                      </td>
                      <td><span class="pill <?= !empty($ag['requires_approval']) ? 'pill-warn' : 'pill-ok' ?>"><?= !empty($ag['requires_approval']) ? 'Required' : 'Auto' ?></span></td>
                      <td><span class="pill <?= $isActive ? 'pill-ok' : 'pill-dead' ?>"><?= so_e($ag['status']) ?></span></td>
                      <td class="col-actions">
                        <?php if ($isAdmin): ?>
                          <div class="row-actions" style="opacity:1;">
                            <form method="post" action="dashboard.php?page=ai_agents" class="inline">
                              <input type="hidden" name="action" value="ai_toggle_agent">
                              <input type="hidden" name="agent_id" value="<?= (int)$ag['id'] ?>">
                              <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                              <button type="submit" class="btn btn-sm <?= $isActive ? 'btn-danger' : 'btn-primary' ?>"><?= $isActive ? 'Pause' : 'Activate' ?></button>
                            </form>
                            <button type="button" class="btn btn-sm" data-ai-agent-edit="<?= $editJson ?>">Edit</button>
                          </div>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </section>
        </div>
        <?php
        return (string)ob_get_clean();
    }

    public static function renderKnowledge(array $entries, string $catFilter, string $langFilter, bool $isAdmin, string $csrfToken): string
    {
        ob_start();
        $cats = ['pricing', 'product_catalog', 'sop', 'brand_voice', 'payment_methods', 'compliance'];
        $langs = ['en', 'ar', 'both'];
        ?>
        <div class="toolbar">
          <form method="get" action="dashboard.php" class="btn-row">
            <input type="hidden" name="page" value="ai_knowledge">
            <select class="select" name="category">
              <option value="">All categories</option>
              <?php foreach ($cats as $c): ?>
                <option value="<?= so_e($c) ?>" <?= $catFilter === $c ? 'selected' : '' ?>><?= so_e($c) ?></option>
              <?php endforeach; ?>
            </select>
            <select class="select" name="lang">
              <option value="">All languages</option>
              <?php foreach ($langs as $l): ?>
                <option value="<?= so_e($l) ?>" <?= $langFilter === $l ? 'selected' : '' ?>><?= so_e(strtoupper($l)) ?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit" class="btn">Filter</button>
          </form>
          <span class="toolbar-spacer"></span>
          <?php if ($isAdmin): ?>
            <button type="button" class="btn btn-primary" data-open="#dlg-ai-kb"><?= so_icon('plus') ?>Add Knowledge Entry</button>
          <?php endif; ?>
        </div>

        <div class="content">
          <section class="panel">
            <div class="panel-head"><h2>Company Knowledge Base</h2><small><?= count($entries) ?> entries</small></div>
            <div class="table-wrap">
              <table class="table" style="min-width:740px;">
                <thead>
                  <tr>
                    <th scope="col">Title</th>
                    <th scope="col">Category</th>
                    <th scope="col">Lang</th>
                    <th scope="col">Status</th>
                    <th scope="col" class="col-actions"><span class="sr-only">Actions</span></th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (empty($entries)): ?>
                    <tr><td colspan="5" class="dim" style="text-align:center; padding:24px;">No knowledge base entries found.</td></tr>
                  <?php else: ?>
                    <?php foreach ($entries as $kb):
                      $kbJson = so_json_attr([
                          'id'       => (int)$kb['id'],
                          'category' => $kb['category'],
                          'title'    => $kb['title'],
                          'content'  => $kb['content'],
                          'lang'     => $kb['lang'],
                      ]);
                    ?>
                      <tr>
                        <td>
                          <div class="cell-main">
                            <strong><?= so_e($kb['title']) ?></strong>
                            <span class="cell-sub truncate" style="max-width:460px;"><?= so_e(substr((string)$kb['content'], 0, 140)) ?></span>
                          </div>
                        </td>
                        <td><span class="tag"><?= so_e($kb['category']) ?></span></td>
                        <td class="mono"><?= so_e(strtoupper((string)$kb['lang'])) ?></td>
                        <td><span class="pill <?= !empty($kb['is_active']) ? 'pill-ok' : 'pill-dead' ?>"><?= !empty($kb['is_active']) ? 'active' : 'disabled' ?></span></td>
                        <td class="col-actions">
                          <?php if ($isAdmin): ?>
                            <div class="row-actions" style="opacity:1;">
                              <button type="button" class="btn btn-sm" data-ai-kb-edit="<?= $kbJson ?>">Edit</button>
                              <form method="post" action="dashboard.php?page=ai_knowledge" class="inline">
                                <input type="hidden" name="action" value="ai_toggle_kb">
                                <input type="hidden" name="kb_id" value="<?= (int)$kb['id'] ?>">
                                <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                                <button type="submit" class="btn btn-sm btn-ghost"><?= !empty($kb['is_active']) ? 'Disable' : 'Enable' ?></button>
                              </form>
                              <form method="post" action="dashboard.php?page=ai_knowledge" class="inline">
                                <input type="hidden" name="action" value="ai_delete_kb">
                                <input type="hidden" name="kb_id" value="<?= (int)$kb['id'] ?>">
                                <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                                <button type="submit" class="btn btn-sm btn-danger" data-confirm="Delete this knowledge entry?">Delete</button>
                              </form>
                            </div>
                          <?php endif; ?>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </section>
        </div>
        <?php
        return (string)ob_get_clean();
    }

    public static function renderFinance(array $invoices, array $receipts, array $kpis, bool $isAdmin, string $csrfToken): string
    {
        ob_start();
        $pendingRcpt = (int)($kpis['pending_receipts'] ?? 0);
        $overdueCnt  = (int)($kpis['overdue_count'] ?? 0);
        $activeInv   = (int)($kpis['active_invoices'] ?? count($invoices));
        ?>
        <section class="strip" aria-label="Finance summary">
          <div class="strip-item">
            <span class="strip-label"><span class="dot dot-accent"></span>Open Receivables (SDG)</span>
            <div class="strip-value"><?= so_e(number_format((float)($kpis['open_sdg'] ?? 0), 0)) ?></div>
            <div class="strip-sub"><?= $activeInv ?> active · USD $<?= so_e(number_format((float)($kpis['open_usd'] ?? 0), 2)) ?></div>
          </div>
          <div class="strip-item">
            <span class="strip-label"><span class="dot <?= $pendingRcpt > 0 ? 'dot-warn' : 'dot-ok' ?>"></span>Pending Receipts</span>
            <div class="strip-value <?= $pendingRcpt > 0 ? 'is-warn' : 'is-ok' ?>"><?= $pendingRcpt ?></div>
            <div class="strip-sub">Bankak · Fawry · OCash queue</div>
          </div>
          <div class="strip-item">
            <span class="strip-label"><span class="dot <?= $overdueCnt > 0 ? 'dot-crit' : 'dot-ok' ?>"></span>Overdue Invoices</span>
            <div class="strip-value <?= $overdueCnt > 0 ? 'is-crit' : 'is-ok' ?>"><?= $overdueCnt ?></div>
            <div class="strip-sub">Day-7 / Day-14 reminders active</div>
          </div>
          <div class="strip-item">
            <span class="strip-label"><span class="dot dot-ok"></span>Collected (Month)</span>
            <div class="strip-value is-ok"><?= so_e(number_format((float)($kpis['collected_sdg'] ?? 0), 0)) ?></div>
            <div class="strip-sub">Verified · USD $<?= so_e(number_format((float)($kpis['collected_usd'] ?? 0), 2)) ?></div>
          </div>
        </section>

        <?php if ($isAdmin): ?>
          <div class="toolbar">
            <div class="btn-row">
              <button type="button" class="btn btn-primary" data-open="#dlg-ai-invoice"><?= so_icon('plus') ?>New Invoice</button>
              <button type="button" class="btn" data-open="#dlg-ai-receipt"><?= so_icon('credit-card') ?>Log Payment Receipt</button>
            </div>
            <div class="toolbar-spacer"></div>
            <form method="post" action="dashboard.php?page=ai_finance" class="inline">
              <input type="hidden" name="action" value="ai_run_collections_sweep">
              <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
              <button type="submit" class="btn"><?= so_icon('sparkles') ?>Run Collections Sweep</button>
            </form>
          </div>
        <?php endif; ?>

        <div class="content">
          <section class="panel">
            <div class="panel-head"><h2>Invoices Ledger</h2><small><?= count($invoices) ?> invoices</small></div>
            <div class="table-wrap">
              <table class="table">
                <thead>
                  <tr>
                    <th scope="col">Invoice #</th>
                    <th scope="col">Client</th>
                    <th scope="col">Channel</th>
                    <th scope="col" class="num">Total / Paid</th>
                    <th scope="col">Due Date</th>
                    <th scope="col">Status</th>
                    <th scope="col" class="col-actions"><span class="sr-only">Actions</span></th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (empty($invoices)): ?>
                    <tr class="state-row">
                      <td colspan="7">
                        <strong>No invoices recorded yet</strong>
                        Convert an approved quote or create a new invoice to start billing.
                        <?php if ($isAdmin): ?>
                          <div style="margin-top:10px;"><button type="button" class="btn btn-primary btn-sm" data-open="#dlg-ai-invoice"><?= so_icon('plus') ?>New Invoice</button></div>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php else: ?>
                    <?php foreach ($invoices as $inv):
                      $st = (string)($inv['status'] ?? 'draft');
                      $stPill = match ($st) {
                          'paid'                   => 'pill-ok',
                          'overdue', 'disputed'    => 'pill-crit',
                          'partially_paid', 'sent' => 'pill-warn',
                          default                  => 'pill-dead',
                      };
                      $rowCls = $st === 'overdue' ? 'row-crit' : ($st === 'partially_paid' ? 'row-warn' : '');
                      $bal = max(0, (float)$inv['total_amount'] - (float)$inv['amount_paid']);
                    ?>
                      <tr class="<?= $rowCls ?>">
                        <td class="mono"><strong><?= so_e($inv['invoice_number']) ?></strong></td>
                        <td>
                          <div class="cell-main">
                            <strong><?= so_e($inv['client_name']) ?></strong>
                            <span class="cell-sub"><?= so_e($inv['client_email'] ?? ($inv['client_phone'] ?? '—')) ?></span>
                          </div>
                        </td>
                        <td><span class="tag"><?= so_e(strtoupper((string)$inv['payment_channel'])) ?></span></td>
                        <td class="num mono">
                          <?= so_e(number_format((float)$inv['total_amount'], 2) . ' ' . $inv['currency']) ?>
                          <div class="cell-sub">Paid: <?= so_e(number_format((float)$inv['amount_paid'], 2)) ?></div>
                        </td>
                        <td class="mono"><?= so_e($inv['due_date']) ?></td>
                        <td><span class="pill <?= $stPill ?>"><?= so_e(ucfirst(str_replace('_', ' ', $st))) ?></span></td>
                        <td class="col-actions">
                          <?php if ($isAdmin && $st !== 'paid'): ?>
                            <div class="row-actions">
                              <button type="button" class="btn btn-sm" data-ai-receipt-open="<?= (int)$inv['id'] ?>" data-ai-receipt-amount="<?= so_e((string)$bal) ?>" data-ai-receipt-currency="<?= so_e($inv['currency']) ?>">Log Receipt</button>
                              <form method="post" action="dashboard.php?page=ai_finance" class="inline">
                                <input type="hidden" name="action" value="ai_trigger_invoice_reminder">
                                <input type="hidden" name="invoice_id" value="<?= (int)$inv['id'] ?>">
                                <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                                <button type="submit" class="btn btn-sm btn-ghost">Remind</button>
                              </form>
                            </div>
                          <?php endif; ?>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </section>

          <section class="panel">
            <div class="panel-head"><h2>Bankak / Fawry / OCash Payment Receipts</h2><small><?= count($receipts) ?> receipts</small></div>
            <div class="table-wrap">
              <table class="table">
                <thead>
                  <tr>
                    <th scope="col">Ref #</th>
                    <th scope="col">Channel</th>
                    <th scope="col">Sender / Invoice</th>
                    <th scope="col" class="num">Amount Claimed</th>
                    <th scope="col">Match Confidence</th>
                    <th scope="col">Flags</th>
                    <th scope="col">Status</th>
                    <th scope="col" class="col-actions"><span class="sr-only">Review</span></th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (empty($receipts)): ?>
                    <tr class="state-row">
                      <td colspan="8"><strong>No payment receipts submitted</strong>Submitted Bankak, Fawry, OCash, and cash receipts appear here for reconciliation.</td>
                    </tr>
                  <?php else: ?>
                    <?php foreach ($receipts as $rc):
                      $vs = (string)($rc['verification_status'] ?? 'pending');
                      $vsPill = match ($vs) {
                          'matched'              => 'pill-ok',
                          'flagged', 'rejected'  => 'pill-crit',
                          default                => 'pill-warn',
                      };
                      $flags = json_decode((string)($rc['anomaly_flags'] ?? '[]'), true) ?: [];
                      $conf  = $rc['confidence_score'] !== null ? (int)round((float)$rc['confidence_score']) : null;
                    ?>
                      <tr class="<?= $vs === 'flagged' ? 'row-crit' : '' ?>">
                        <td class="mono"><strong><?= so_e($rc['transaction_ref']) ?></strong></td>
                        <td><span class="tag"><?= so_e(strtoupper((string)$rc['payment_channel'])) ?></span></td>
                        <td>
                          <div class="cell-main">
                            <strong><?= so_e($rc['sender_name'] ?? '—') ?></strong>
                            <span class="cell-sub"><?= so_e($rc['invoice_number'] ?? 'Unlinked') ?></span>
                          </div>
                        </td>
                        <td class="num mono"><?= so_e(number_format((float)$rc['amount_claimed'], 2) . ' ' . $rc['currency']) ?></td>
                        <td style="min-width:130px;">
                          <?php if ($conf !== null): ?>
                            <div class="meter-head"><span class="num"><?= $conf ?>%</span></div>
                            <div class="meter"><i class="<?= $conf < 60 ? 'is-crit' : ($conf < 85 ? 'is-warn' : '') ?>" style="--v:<?= min(100, max(0, $conf)) ?>%"></i></div>
                          <?php else: ?>
                            <span class="is-muted">—</span>
                          <?php endif; ?>
                        </td>
                        <td>
                          <?php if (!empty($flags)): ?>
                            <?php foreach ($flags as $fl): ?>
                              <span class="pill pill-crit"><?= so_e((string)$fl) ?></span>
                            <?php endforeach; ?>
                          <?php else: ?>
                            <span class="pill pill-ok">Clean</span>
                          <?php endif; ?>
                        </td>
                        <td><span class="pill <?= $vsPill ?>"><?= so_e(ucfirst($vs)) ?></span></td>
                        <td class="col-actions">
                          <a href="dashboard.php?page=ai_approvals" class="btn btn-sm">Review</a>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </section>
        </div>
        <?php
        return (string)ob_get_clean();
    }

    public static function renderGrowth(array $calendar, array $leads, array $kpis, bool $isAdmin, string $csrfToken, array $socialAccounts = [], array $socialPosts = []): string
    {
        ob_start();
        $awaiting = (int)($kpis['awaiting_signoff'] ?? 0);
        $hotLeads = (int)($kpis['handed_off_leads'] ?? 0);
        ?>
        <section class="strip" aria-label="Growth and content summary">
          <div class="strip-item">
            <span class="strip-label"><span class="dot dot-dead"></span>Content Pipeline</span>
            <div class="strip-value"><?= (int)($kpis['drafted_content'] ?? 0) ?></div>
            <div class="strip-sub">Blog &amp; social calendar</div>
          </div>
          <div class="strip-item">
            <span class="strip-label"><span class="dot dot-accent"></span>Awaiting Sign-Off</span>
            <div class="strip-value is-info"><?= $awaiting ?></div>
            <div class="strip-sub">Ready in Approvals inbox</div>
          </div>
          <div class="strip-item">
            <span class="strip-label"><span class="dot dot-warn"></span>Captured Leads</span>
            <div class="strip-value"><?= (int)($kpis['total_leads'] ?? 0) ?></div>
            <div class="strip-sub">WhatsApp · FB · IG · Web</div>
          </div>
          <div class="strip-item">
            <span class="strip-label"><span class="dot dot-ok"></span>Hot Handoffs (CRO)</span>
            <div class="strip-value is-ok"><?= $hotLeads ?></div>
            <div class="strip-sub">Auto-routed to sales</div>
          </div>
        </section>

        <?php if ($isAdmin): ?>
          <div class="toolbar">
            <div class="btn-row">
              <button type="button" class="btn btn-primary" data-open="#dlg-ai-content"><?= so_icon('plus') ?>New Content / Ad</button>
              <button type="button" class="btn" data-open="#dlg-ai-social-lead"><?= so_icon('sparkles') ?>Simulate DM Lead</button>
            </div>
            <div class="toolbar-spacer"></div>
            <form method="post" action="dashboard.php?page=ai_growth" class="inline">
              <input type="hidden" name="action" value="ai_run_marketing_sweep">
              <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
              <button type="submit" class="btn"><?= so_icon('sparkles') ?>Generate Weekly Plan</button>
            </form>
          </div>
        <?php endif; ?>

        <div class="content">
          <section class="panel">
            <div class="panel-head"><h2>Bilingual Content &amp; Ad Calendar</h2><small><?= count($calendar) ?> items</small></div>
            <div class="table-wrap">
              <table class="table">
                <thead>
                  <tr>
                    <th scope="col">Date</th>
                    <th scope="col">Channel</th>
                    <th scope="col">Type</th>
                    <th scope="col">Topic &amp; Keywords</th>
                    <th scope="col">Lang</th>
                    <th scope="col">Status</th>
                    <th scope="col" class="col-actions"><span class="sr-only">Review</span></th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (empty($calendar)): ?>
                    <tr class="state-row">
                      <td colspan="7"><strong>No content planned yet</strong>Generate a weekly plan or create a new content/ad request.</td>
                    </tr>
                  <?php else: ?>
                    <?php foreach ($calendar as $c):
                      $cst = (string)($c['status'] ?? 'planned');
                      $cPill = match ($cst) {
                          'approved', 'published'        => 'pill-ok',
                          'awaiting_approval', 'drafted' => 'pill-warn',
                          'rejected'                     => 'pill-crit',
                          default                        => 'pill-dead',
                      };
                      $langBadge = strtoupper((string)$c['language']) === 'BOTH' ? 'AR+EN' : strtoupper((string)$c['language']);
                    ?>
                      <tr>
                        <td class="mono"><?= so_e($c['scheduled_date']) ?></td>
                        <td><span class="tag"><?= so_e($c['channel']) ?></span></td>
                        <td><?= so_e(str_replace('_', ' ', $c['content_type'])) ?></td>
                        <td title="<?= so_e($c['topic_title']) ?>">
                          <div class="cell-main">
                            <strong class="truncate" style="max-width:340px;"><?= so_e($c['topic_title']) ?></strong>
                            <span class="cell-sub truncate" style="max-width:340px;"><?= so_e($c['seo_keywords'] ?? $c['campaign_name']) ?></span>
                          </div>
                        </td>
                        <td><span class="tag mono"><?= so_e($langBadge) ?></span></td>
                        <td><span class="pill <?= $cPill ?>"><?= so_e(ucfirst(str_replace('_', ' ', $cst))) ?></span></td>
                        <td class="col-actions">
                          <?php if (!empty($c['approval_id'])): ?>
                            <a href="dashboard.php?page=ai_approvals&approval_id=<?= (int)$c['approval_id'] ?>" class="btn btn-sm">Review</a>
                          <?php endif; ?>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </section>

          <section class="panel">
            <div class="panel-head"><h2>Captured Social &amp; DM Leads</h2><small><?= count($leads) ?> leads</small></div>
            <div class="table-wrap">
              <table class="table">
                <thead>
                  <tr>
                    <th scope="col">Lead</th>
                    <th scope="col">Source</th>
                    <th scope="col">Product Interest</th>
                    <th scope="col">Intent</th>
                    <th scope="col">CRO Handoff</th>
                    <th scope="col">Received</th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (empty($leads)): ?>
                    <tr class="state-row">
                      <td colspan="6"><strong>No social or DM leads captured</strong>Incoming WhatsApp, Facebook, Instagram, and landing leads appear here.</td>
                    </tr>
                  <?php else: ?>
                    <?php foreach ($leads as $ml):
                      $int = (string)($ml['intent_score'] ?? 'medium');
                      $iPill = $int === 'high' ? 'pill-ok' : ($int === 'low' ? 'pill-dead' : 'pill-info');
                    ?>
                      <tr>
                        <td>
                          <div class="cell-main">
                            <strong><?= so_e($ml['lead_name']) ?></strong>
                            <span class="cell-sub"><?= so_e($ml['external_handle'] ?: ($ml['phone'] ?: ($ml['email'] ?: '—'))) ?></span>
                          </div>
                        </td>
                        <td><span class="tag"><?= so_e(str_replace('_', ' ', $ml['source_channel'])) ?></span></td>
                        <td><?= so_e($ml['interested_product'] ?? 'Pending triage') ?></td>
                        <td><span class="pill <?= $iPill ?>"><?= so_e(ucfirst($int)) ?></span></td>
                        <td class="mono">
                          <?php if (!empty($ml['handed_off_task_id'])): ?>
                            <a href="dashboard.php?page=ai_approvals">Task #<?= (int)$ml['handed_off_task_id'] ?></a>
                          <?php else: ?>
                            <span class="is-muted">Queued</span>
                          <?php endif; ?>
                        </td>
                        <td class="mono"><?= so_e(substr((string)$ml['created_at'], 0, 16)) ?></td>
                      </tr>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </section>

          <div class="cmd-grid" style="margin-top:16px;">
            <section class="panel">
              <div class="panel-head">
                <h2>Outbound Social Posts Ledger</h2>
                <div class="btn-row">
                  <small><?= count($socialPosts) ?> posts</small>
                  <?php if ($isAdmin): ?>
                    <form method="post" action="dashboard.php?page=ai_growth" class="inline">
                      <input type="hidden" name="action" value="ai_social_sync">
                      <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                      <button type="submit" class="btn btn-sm">Sync Engagement</button>
                    </form>
                  <?php endif; ?>
                </div>
              </div>
              <div class="table-wrap">
                <table class="table">
                  <thead>
                    <tr>
                      <th scope="col">Platform</th>
                      <th scope="col">Caption</th>
                      <th scope="col">Lang</th>
                      <th scope="col">Engagement</th>
                      <th scope="col">Status</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php if (empty($socialPosts)): ?>
                      <tr class="state-row"><td colspan="5"><strong>No social posts yet</strong>Publish or schedule a post to Facebook, Instagram, or LinkedIn.</td></tr>
                    <?php else: ?>
                      <?php foreach ($socialPosts as $sp):
                        $spSt = (string)($sp['status'] ?? 'draft');
                        $spPill = $spSt === 'published' ? 'pill-ok' : ($spSt === 'scheduled' ? 'pill-info' : ($spSt === 'failed' ? 'pill-crit' : 'pill-warn'));
                      ?>
                        <tr>
                          <td><span class="tag"><?= so_e(ucfirst((string)$sp['platform'])) ?></span></td>
                          <td>
                            <div class="cell-main">
                              <strong class="truncate" style="max-width:300px;"><?= so_e((string)$sp['caption']) ?></strong>
                              <?php if (!empty($sp['external_post_url'])): ?>
                                <a class="cell-sub mono" href="<?= so_e((string)$sp['external_post_url']) ?>" target="_blank" rel="noopener"><?= so_e((string)$sp['external_post_id']) ?></a>
                              <?php elseif (!empty($sp['scheduled_for'])): ?>
                                <span class="cell-sub mono">Scheduled: <?= so_e((string)$sp['scheduled_for']) ?> UTC</span>
                              <?php endif; ?>
                            </div>
                          </td>
                          <td><span class="tag mono"><?= so_e(strtoupper((string)$sp['language'])) ?></span></td>
                          <td class="mono"><?= (int)($sp['likes_count'] ?? 0) ?> likes · <?= (int)($sp['comments_count'] ?? 0) ?> cmts</td>
                          <td><span class="pill <?= $spPill ?>"><?= so_e(ucfirst($spSt)) ?></span></td>
                        </tr>
                      <?php endforeach; ?>
                    <?php endif; ?>
                  </tbody>
                </table>
              </div>
              <?php if ($isAdmin && !empty($socialAccounts)): ?>
                <div class="panel-body" style="border-top:1px solid var(--line);">
                  <form method="post" action="dashboard.php?page=ai_growth" class="stack" style="gap:8px;">
                    <input type="hidden" name="action" value="ai_social_publish">
                    <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                    <div class="field-row">
                      <select class="select" name="platform" aria-label="Social Platform">
                        <option value="facebook">Facebook Page</option>
                        <option value="instagram">Instagram Business</option>
                        <option value="linkedin">LinkedIn Company</option>
                        <option value="x">X (Twitter)</option>
                        <option value="whatsapp">WhatsApp Business</option>
                        <option value="telegram">Telegram Channel</option>
                        <option value="youtube">YouTube (Optional)</option>
                      </select>
                      <select class="select" name="language" aria-label="Post Language">
                        <option value="bilingual">Bilingual (EN+AR)</option>
                        <option value="en">English</option>
                        <option value="ar">Arabic</option>
                      </select>
                    </div>
                    <textarea class="textarea" name="caption" rows="2" placeholder="Write post caption (EN/AR)…" required></textarea>
                    <div class="field-row">
                      <input class="input" type="url" name="media_url" placeholder="Public HTTPS image URL (required for Instagram)">
                      <input class="input mono" type="text" name="scheduled_for" placeholder="Optional schedule: YYYY-MM-DD HH:MM:SS">
                    </div>
                    <div class="btn-row">
                      <button type="submit" name="publish_now" value="1" class="btn btn-sm btn-primary">Publish / Schedule Post</button>
                    </div>
                  </form>
                </div>
              <?php endif; ?>
            </section>

            <aside class="hf-side">
              <section class="panel">
                <div class="panel-head"><h2>Connected Social Channels</h2><small><?= count($socialAccounts) ?> channels</small></div>
                <ul class="list">
                  <?php if (empty($socialAccounts)): ?>
                    <li><span class="dim">No social channels connected yet.</span></li>
                  <?php else: ?>
                    <?php foreach ($socialAccounts as $sa):
                      $saOn = ($sa['status'] ?? '') === 'connected';
                    ?>
                      <li>
                        <div class="list-main">
                          <strong><span class="tag"><?= so_e(ucfirst((string)$sa['platform'])) ?></span> <?= so_e((string)$sa['account_name']) ?></strong>
                          <span class="cell-sub mono"><?= so_e((string)$sa['account_external_id']) ?> · <?= so_e((string)$sa['status']) ?></span>
                        </div>
                        <?php if ($isAdmin && $saOn): ?>
                          <form method="post" action="dashboard.php?page=ai_growth" class="inline">
                            <input type="hidden" name="action" value="ai_social_disconnect">
                            <input type="hidden" name="account_id" value="<?= (int)$sa['id'] ?>">
                            <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                            <button type="submit" class="btn btn-sm btn-ghost">Disconnect</button>
                          </form>
                        <?php endif; ?>
                      </li>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </ul>
                <?php if ($isAdmin): ?>
                  <div class="panel-body" style="border-top:1px solid var(--line);">
                    <form method="post" action="dashboard.php?page=ai_growth" class="stack" style="gap:8px;">
                      <input type="hidden" name="action" value="ai_social_connect">
                      <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                      <select class="select" name="platform" aria-label="Platform">
                        <option value="facebook">Facebook Page</option>
                        <option value="instagram">Instagram Business</option>
                        <option value="linkedin">LinkedIn Company</option>
                        <option value="x">X (Twitter)</option>
                        <option value="whatsapp">WhatsApp Business</option>
                        <option value="telegram">Telegram Channel</option>
                        <option value="youtube">YouTube (Optional)</option>
                      </select>
                      <input class="input" type="text" name="account_name" placeholder="Account name e.g. Algale Tech Official" required>
                      <input class="input mono" type="text" name="account_external_id" placeholder="Page / IG / Org URN ID" required>
                      <input class="input mono" type="password" name="access_token" placeholder="Access Token (or sandbox_...)" required>
                      <button type="submit" class="btn btn-sm">Connect Channel</button>
                    </form>
                  </div>
                <?php endif; ?>
              </section>
            </aside>
          </div>
        </div>
        <?php
        return (string)ob_get_clean();
    }

    public static function renderDelivery(array $projects, array $kpis, bool $isAdmin, string $csrfToken, array $sops = []): string
    {
        ob_start();
        $qaPending = (int)($kpis['pending_qa'] ?? 0);
        $stalled   = (int)($kpis['stalled_projects'] ?? 0);
        ?>
        <section class="strip" aria-label="Delivery and SOPs summary">
          <div class="strip-item">
            <span class="strip-label"><span class="dot dot-accent"></span>Active Rollouts</span>
            <div class="strip-value is-info"><?= (int)($kpis['active_projects'] ?? 0) ?></div>
            <div class="strip-sub">Onboarding &amp; configuration</div>
          </div>
          <div class="strip-item">
            <span class="strip-label"><span class="dot <?= $qaPending > 0 ? 'dot-warn' : 'dot-ok' ?>"></span>QA Audit Queue</span>
            <div class="strip-value <?= $qaPending > 0 ? 'is-warn' : 'is-ok' ?>"><?= $qaPending ?></div>
            <div class="strip-sub">Pre-release checklist</div>
          </div>
          <div class="strip-item">
            <span class="strip-label"><span class="dot <?= $stalled > 0 ? 'dot-crit' : 'dot-ok' ?>"></span>Stalled Projects</span>
            <div class="strip-value <?= $stalled > 0 ? 'is-crit' : 'is-ok' ?>"><?= $stalled ?></div>
            <div class="strip-sub">&gt;48h without check-in</div>
          </div>
          <div class="strip-item">
            <span class="strip-label"><span class="dot dot-ok"></span>Published SOPs</span>
            <div class="strip-value is-ok"><?= (int)($kpis['published_sops'] ?? count($sops)) ?></div>
            <div class="strip-sub">Live in agent memory</div>
          </div>
        </section>

        <?php if ($isAdmin): ?>
          <div class="toolbar">
            <div class="btn-row">
              <button type="button" class="btn btn-primary" data-open="#dlg-ai-project"><?= so_icon('plus') ?>New Client Rollout</button>
              <button type="button" class="btn" data-open="#dlg-ai-sop"><?= so_icon('book-open') ?>Draft SOP from Notes</button>
            </div>
            <div class="toolbar-spacer"></div>
            <form method="post" action="dashboard.php?page=ai_delivery" class="inline">
              <input type="hidden" name="action" value="ai_run_delivery_sweep">
              <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
              <button type="submit" class="btn"><?= so_icon('sparkles') ?>Run Delivery Check</button>
            </form>
          </div>
        <?php endif; ?>

        <div class="content">
          <section class="panel">
            <div class="panel-head"><h2>Client Software Deployments</h2><small><?= count($projects) ?> projects</small></div>
            <div class="table-wrap">
              <table class="table">
                <thead>
                  <tr>
                    <th scope="col">Project Code</th>
                    <th scope="col">Client</th>
                    <th scope="col">Product</th>
                    <th scope="col">Stage</th>
                    <th scope="col">QA Status</th>
                    <th scope="col">Target Go-Live</th>
                    <th scope="col" class="col-actions"><span class="sr-only">Actions</span></th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (empty($projects)): ?>
                    <tr class="state-row">
                      <td colspan="7"><strong>No client rollouts yet</strong>Create a new client deployment to generate onboarding kits and track QA.</td>
                    </tr>
                  <?php else: ?>
                    <?php foreach ($projects as $pr):
                      $stg = (string)($pr['stage'] ?? 'onboarding');
                      $stgPill = $stg === 'live' ? 'pill-ok' : ($stg === 'stalled' ? 'pill-crit' : 'pill-warn');
                      $qa = (string)($pr['qa_status'] ?? 'pending');
                      $qaPill = $qa === 'passed' ? 'pill-ok' : ($qa === 'failed' ? 'pill-crit' : 'pill-warn');
                    ?>
                      <tr class="<?= ($stg === 'stalled' || $qa === 'failed') ? 'row-crit' : '' ?>">
                        <td class="mono"><strong><?= so_e($pr['project_code']) ?></strong></td>
                        <td>
                          <div class="cell-main">
                            <strong><?= so_e($pr['client_name']) ?></strong>
                            <span class="cell-sub"><?= so_e($pr['client_email'] ?? ($pr['client_phone'] ?? '—')) ?></span>
                          </div>
                        </td>
                        <td><span class="tag"><?= so_e($pr['product_name']) ?></span></td>
                        <td><span class="pill <?= $stgPill ?>"><?= so_e(ucfirst(str_replace('_', ' ', $stg))) ?></span></td>
                        <td><span class="pill <?= $qaPill ?>"><?= so_e(ucfirst($qa)) ?></span></td>
                        <td class="mono"><?= so_e($pr['target_golive_date']) ?></td>
                        <td class="col-actions">
                          <?php if ($isAdmin): ?>
                            <form method="post" action="dashboard.php?page=ai_delivery" class="inline">
                              <input type="hidden" name="action" value="ai_run_project_qa">
                              <input type="hidden" name="project_id" value="<?= (int)$pr['id'] ?>">
                              <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                              <button type="submit" class="btn btn-sm">Run QA Audit</button>
                            </form>
                          <?php endif; ?>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </section>

          <section class="panel">
            <div class="panel-head">
              <h2>Recent SOPs &amp; Knowledge Base Entries</h2>
              <a href="dashboard.php?page=ai_knowledge" class="btn btn-sm btn-ghost">View Knowledge Base</a>
            </div>
            <div class="table-wrap">
              <table class="table">
                <thead>
                  <tr>
                    <th scope="col">Title</th>
                    <th scope="col">Language</th>
                    <th scope="col">Status</th>
                    <th scope="col">Updated</th>
                    <th scope="col" class="col-actions"><span class="sr-only">Open</span></th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (empty($sops)): ?>
                    <tr class="state-row">
                      <td colspan="5"><strong>No published SOPs yet</strong>Draft an SOP from technical notes and approve it to publish into agent memory.</td>
                    </tr>
                  <?php else: ?>
                    <?php foreach ($sops as $sp): ?>
                      <tr>
                        <td><strong><?= so_e($sp['title']) ?></strong></td>
                        <td><span class="tag mono"><?= so_e(strtoupper((string)$sp['lang'])) ?></span></td>
                        <td><span class="pill pill-ok">Active</span></td>
                        <td class="mono"><?= so_e(substr((string)($sp['updated_at'] ?? ''), 0, 16)) ?></td>
                        <td class="col-actions"><a href="dashboard.php?page=ai_knowledge&cat=sop" class="btn btn-sm">Open</a></td>
                      </tr>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </section>
        </div>
        <?php
        return (string)ob_get_clean();
    }

    public static function renderCommander(array $pulse, array $messages, array $memories, array $policies, int $sessionId, bool $isAdmin, string $csrfToken, ?array $pendingAction = null, array $cloudMeta = []): string
    {
        ob_start();
        $depOnline  = (int)($pulse['deployments_online'] ?? 0);
        $depTotal   = (int)($pulse['deployments_total'] ?? 0);
        $expLic     = (int)($pulse['expiring_licenses_7d'] ?? 0);
        $pendAppr   = (int)($pulse['pending_approvals'] ?? 0);
        $openSdg    = (float)($pulse['open_sdg'] ?? 0);
        $openUsd    = (float)($pulse['open_usd'] ?? 0);
        $pendRcpt   = (int)($pulse['pending_receipts'] ?? 0);
        $memCount   = count($memories);
        $activeBrain = (string)($cloudMeta['active_brain'] ?? 'openai/gpt-oss-120b');
        $workerStat  = is_array($cloudMeta['worker_status'] ?? null) ? $cloudMeta['worker_status'] : [];
        $lastRun     = $workerStat['last_run'] ?? null;
        $queuedTasks = (int)($workerStat['queued_tasks'] ?? 0);
        $workflows   = is_array($cloudMeta['workflows'] ?? null) ? $cloudMeta['workflows'] : [];
        $routines    = is_array($cloudMeta['routines'] ?? null) ? $cloudMeta['routines'] : [];
        $connections = is_array($cloudMeta['connections'] ?? null) ? $cloudMeta['connections'] : [];
        $files       = is_array($cloudMeta['files'] ?? null) ? $cloudMeta['files'] : [];
        $formPage    = (string)($cloudMeta['form_page'] ?? 'ai_commander');
        $embed       = !empty($cloudMeta['embed']);
        $brainOptions = [
            'openai/gpt-oss-120b'                         => 'Groq · GPT-OSS 120B',
            'qwen/qwen3.8-27b'                            => 'Groq · Qwen 3.8 27B',
            'openai/gpt-oss-20b'                          => 'Groq · GPT-OSS 20B',
            'openrouter/google/gemma-4-27b-it:free'       => 'OpenRouter · Gemma 4 27B (Free)',
            'openrouter/qwen/qwen-2.5-72b-instruct:free'  => 'OpenRouter · Qwen 2.5 72B (Free)',
        ];
        ?>
        <?php if (!$embed): ?>
        <section class="strip" aria-label="Executive Commander pulse">
          <div class="strip-item">
            <span class="strip-label"><span class="dot <?= $depTotal > 0 && $depOnline === $depTotal ? 'dot-ok' : 'dot-accent' ?>"></span>Fleet &amp; Licenses</span>
            <div class="strip-value is-info"><?= $depOnline ?> / <?= $depTotal ?></div>
            <div class="strip-sub"><?= $expLic ?> expiring within 7d</div>
          </div>
          <div class="strip-item">
            <span class="strip-label"><span class="dot <?= $pendAppr > 0 ? 'dot-warn' : 'dot-ok' ?>"></span>Approval Queue</span>
            <div class="strip-value <?= $pendAppr > 0 ? 'is-warn' : 'is-ok' ?>"><?= $pendAppr ?></div>
            <div class="strip-sub">Across all 17 Groq agents</div>
          </div>
          <div class="strip-item">
            <span class="strip-label"><span class="dot <?= $pendRcpt > 0 ? 'dot-warn' : 'dot-accent' ?>"></span>Open Receivables</span>
            <div class="strip-value"><?= so_e(number_format($openSdg, 0)) ?> <span class="cell-sub">SDG</span></div>
            <div class="strip-sub">USD $<?= so_e(number_format($openUsd, 2)) ?> · <?= $pendRcpt ?> pending receipts</div>
          </div>
          <div class="strip-item">
            <span class="strip-label"><span class="dot dot-ok"></span>Commander Memory</span>
            <div class="strip-value is-ok"><?= $memCount ?></div>
            <div class="strip-sub">Directives &amp; client profiles</div>
          </div>
        </section>

        <div class="content">
          <?php endif; ?>
          <div class="cmd-grid">
            <!-- Left 70%: Executive Command Console -->
            <section class="panel">
              <div class="hud-bar">
                <div class="hud-status">
                  <span class="hud-online"><span class="dot dot-ok"></span>FRIDAY ONLINE</span>
                  <span class="pill pill-info mono"><?= so_e($activeBrain) ?> · 24/7 Cloud</span>
                  <span class="pill <?= $lastRun ? 'pill-ok' : 'pill-dead' ?>">Voice: en-GB Ready</span>
                  <span class="mono cell-sub">#<?= (int)$sessionId ?> · <?= $queuedTasks ?> queued</span>
                </div>
                <div class="btn-row">
                  <?php if ($isAdmin): ?>
                    <form method="post" action="dashboard.php?page=<?= so_e($formPage) ?>" class="inline">
                      <input type="hidden" name="action" value="ai_cmd_switch_brain">
                      <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                      <select class="select" name="model" aria-label="Active Commander Brain" data-auto-submit>
                        <?php foreach ($brainOptions as $mVal => $mLabel): ?>
                          <option value="<?= so_e($mVal) ?>" <?= $activeBrain === $mVal ? 'selected' : '' ?>><?= so_e($mLabel) ?></option>
                        <?php endforeach; ?>
                        <?php if (!isset($brainOptions[$activeBrain])): ?>
                          <option value="<?= so_e($activeBrain) ?>" selected><?= so_e($activeBrain) ?></option>
                        <?php endif; ?>
                      </select>
                    </form>
                    <form method="post" action="dashboard.php?page=<?= so_e($formPage) ?>" class="inline">
                      <input type="hidden" name="action" value="ai_cmd_run_worker">
                      <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                      <button type="submit" class="btn btn-sm btn-primary">Run Cloud Tick Now</button>
                    </form>
                  <?php endif; ?>
                  <button type="button" class="btn btn-sm" id="cmd-cloud-voice-toggle" data-cmd-cloud-voice aria-pressed="false">Cloud Voice: Off</button>
                  <button type="button" class="btn btn-sm" id="cmd-tts-toggle" data-cmd-tts aria-pressed="false">Speak Reply: Off</button>
                  <select class="select" id="cmd-voice-select" data-cmd-voice-select aria-label="British English Voice" style="max-width:170px;">
                    <option value="">en-GB Auto (British)</option>
                  </select>
                  <button type="button" class="btn btn-sm" data-cmd-voice-test>Test Voice</button>
                  <a href="dashboard.php?page=ai_mobile" class="btn btn-sm">Mobile &amp; QR Pair</a>
                  <?php if ($isAdmin): ?>
                    <form method="post" action="dashboard.php?page=<?= so_e($formPage) ?>" class="inline">
                      <input type="hidden" name="action" value="ai_cmd_new_session">
                      <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                      <button type="submit" class="btn btn-sm">New Thread</button>
                    </form>
                  <?php endif; ?>
                </div>
              </div>
              <?php
                $recentTools = [];
                foreach (array_reverse($messages) as $rm) {
                    if (!empty($rm['tool_calls_json'])) {
                        $arr = json_decode((string)$rm['tool_calls_json'], true) ?: [];
                        foreach ($arr as $tc) {
                            if (!empty($tc['tool'])) $recentTools[] = (string)$tc['tool'];
                        }
                    }
                    if (count($recentTools) >= 5) break;
                }
                $hudState = $pendingAction ? 'Awaiting Confirmation' : ($queuedTasks > 0 ? 'Worker Executing' : 'Standby');
              ?>
              <div class="hud-telemetry">
                <span>State: <strong class="<?= $pendingAction ? 'is-warn' : 'is-ok' ?>"><?= so_e($hudState) ?></strong> · Tools Turn Thinking Into Doing</span>
                <div class="hud-telemetry-tools">
                  <?php if (empty($recentTools)): ?>
                    <span class="tag mono">get_executive_pulse</span>
                    <span class="tag mono">inspect_fleet_deployments</span>
                    <span class="tag mono">run_security_audit</span>
                  <?php else: ?>
                    <?php foreach (array_slice(array_unique($recentTools), 0, 5) as $rtName): ?>
                      <span class="pill pill-ok mono">✓ <?= so_e($rtName) ?></span>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </div>
              </div>

              <div class="cmd-stream" id="cmd-stream" data-session-id="<?= (int)$sessionId ?>" data-csrf="<?= so_e($csrfToken) ?>">
                <?php if (empty($messages)): ?>
                  <div class="alert alert-info">
                    <div>
                      <strong>Friday Ready</strong>
                      <div class="cell-sub" style="margin-top:4px;">Ask Friday in English or Arabic. Friday governs SpectraOps fleet, licenses, finance, approvals, files, and all 18 agents.</div>
                    </div>
                  </div>
                <?php else: ?>
                  <?php foreach ($messages as $m):
                    if (($m['role'] ?? '') === 'tool') continue;
                    $isUser = ($m['role'] ?? '') === 'user';
                    $tCalls = !empty($m['tool_calls_json']) ? (json_decode((string)$m['tool_calls_json'], true) ?: []) : [];
                  ?>
                    <div class="cmd-msg <?= $isUser ? 'is-user' : '' ?>">
                      <div class="cmd-msg-head">
                        <strong><?= $isUser ? 'Ali (GM)' : 'Friday' ?></strong>
                        <span class="mono"><?= so_e(substr((string)($m['created_at'] ?? ''), 11, 5)) ?></span>
                      </div>
                      <?php if (!empty($tCalls)): ?>
                        <div class="cmd-tools">
                          <?php foreach ($tCalls as $tc):
                            $tSt = (string)($tc['status'] ?? 'ok');
                            $tPill = $tSt === 'ok' ? 'pill-ok' : ($tSt === 'awaiting_confirm' ? 'pill-warn' : 'pill-crit');
                          ?>
                            <span class="pill <?= $tPill ?> mono"><?= so_e(($tSt === 'ok' ? '✓ ' : '') . ($tc['tool'] ?? 'tool')) ?></span>
                          <?php endforeach; ?>
                        </div>
                      <?php endif; ?>
                      <div class="cmd-msg-body" dir="auto"<?= !$isUser ? ' data-spoken-reply="' . so_e(CloudVoiceService::toSpokenText((string)$m['content'])) . '"' : '' ?>><?= so_e((string)$m['content']) ?></div>
                    </div>
                  <?php endforeach; ?>
                <?php endif; ?>

                <?php if ($pendingAction && $isAdmin): ?>
                  <div class="alert alert-warning" id="cmd-pending-card">
                    <div style="flex:1;">
                      <strong>Confirmation Required: <span class="mono"><?= so_e($pendingAction['tool_name']) ?></span></strong>
                      <div class="cell-sub" style="margin-top:4px;"><?= so_e($pendingAction['summary'] ?? '') ?></div>
                      <div class="btn-row" style="margin-top:10px;">
                        <form method="post" action="dashboard.php?page=<?= so_e($formPage) ?>" class="inline">
                          <input type="hidden" name="action" value="ai_cmd_confirm">
                          <input type="hidden" name="session_id" value="<?= (int)$sessionId ?>">
                          <input type="hidden" name="tool_name" value="<?= so_e($pendingAction['tool_name']) ?>">
                          <input type="hidden" name="args_json" value="<?= so_e(json_encode($pendingAction['args'] ?? [], JSON_UNESCAPED_UNICODE)) ?>">
                          <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                          <button type="submit" class="btn btn-sm btn-primary">Confirm &amp; Execute</button>
                        </form>
                        <button type="button" class="btn btn-sm" data-cmd-dismiss="#cmd-pending-card">Cancel</button>
                      </div>
                    </div>
                  </div>
                <?php endif; ?>
              </div>

              <?php if ($isAdmin): ?>
                <div class="cmd-compose">
                  <div class="chips" aria-label="Quick commands and routines">
                    <?php foreach ($routines as $rt): ?>
                      <form method="post" action="dashboard.php?page=<?= so_e($formPage) ?>" class="inline">
                        <input type="hidden" name="action" value="ai_cmd_run_routine">
                        <input type="hidden" name="session_id" value="<?= (int)$sessionId ?>">
                        <input type="hidden" name="slug" value="<?= so_e((string)$rt['slug']) ?>">
                        <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                        <button type="submit" class="chip"><?= so_e((string)$rt['title']) ?></button>
                      </form>
                    <?php endforeach; ?>
                    <button type="button" class="chip" data-cmd-preset="Run a System & Fleet Health Check across deployments, licenses, and open errors.">System &amp; Fleet Health Check</button>
                    <button type="button" class="chip" data-cmd-preset="Review Pending Approvals and summarize any high-risk items.">Review Pending Approvals</button>
                    <button type="button" class="chip" data-cmd-preset="Check Overdue Invoices & Bankak Sweep status.">Overdue Invoices &amp; Bankak Sweep</button>
                  </div>
                  <form method="post" action="dashboard.php?page=<?= so_e($formPage) ?>" id="cmd-form" class="cmd-compose-row">
                    <input type="hidden" name="action" value="ai_cmd_chat">
                    <input type="hidden" name="session_id" value="<?= (int)$sessionId ?>">
                    <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                    <label for="cmd-input" class="sr-only">Command</label>
                    <input class="input" type="text" id="cmd-input" name="message" placeholder="Ask Friday in English or Arabic…" required autocomplete="off">
                    <button type="button" class="btn btn-icon" id="cmd-mic-btn" data-cmd-mic title="Voice input" aria-label="Voice input"><?= so_icon('activity') ?></button>
                    <button type="submit" class="btn btn-primary">Send</button>
                  </form>
                </div>
              <?php endif; ?>
            </section>

            <!-- Right 30%: Persistent Memory & Autonomy Guardrails -->
            <aside class="hf-side">
              <?php
                $coveredCats = [];
                foreach ($memories as $cm) {
                    if (!isset($cm['is_active']) || !empty($cm['is_active'])) {
                        $coveredCats[(string)($cm['category'] ?? $cm['scope'] ?? 'business_profile')] = true;
                    }
                }
                $corePillars = ['business_profile', 'products_pricing', 'contacts_channels', 'operations_rules'];
                $hit = 0;
                foreach ($corePillars as $cp) { if (!empty($coveredCats[$cp])) $hit++; }
                $readinessPct = (int)round(($hit / count($corePillars)) * 100);
              ?>
              <section class="panel">
                <div class="panel-head">
                  <h2>Active Memory Bank</h2>
                  <div class="btn-row">
                    <span class="pill <?= $readinessPct >= 75 ? 'pill-ok' : 'pill-warn' ?>"><?= $readinessPct ?>% Trained</span>
                    <small><?= $memCount ?> rules</small>
                  </div>
                </div>
                <ul class="list">
                  <?php if (empty($memories)): ?>
                    <li><span class="dim">No persistent directives yet. Teach Friday below.</span></li>
                  <?php else: ?>
                    <?php foreach ($memories as $mem):
                      $mCat = (string)($mem['category'] ?? $mem['scope'] ?? 'business_fact');
                      $mActive = !isset($mem['is_active']) || !empty($mem['is_active']);
                      $mCore = !empty($mem['is_core']);
                    ?>
                      <li>
                        <div class="list-main">
                          <strong>
                            <span class="tag"><?= so_e($mCat) ?></span>
                            <?php if ($mCore): ?><span class="pill pill-info">Core</span><?php endif; ?>
                            <span class="mono"><?= so_e($mem['entity_key']) ?></span>
                          </strong>
                          <span class="cell-sub"><?= so_e($mem['summary']) ?></span>
                        </div>
                        <?php if ($isAdmin): ?>
                          <div class="btn-row">
                            <form method="post" action="dashboard.php?page=<?= so_e($formPage) ?>" class="inline">
                              <input type="hidden" name="action" value="ai_cmd_toggle_memory">
                              <input type="hidden" name="memory_id" value="<?= (int)$mem['id'] ?>">
                              <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                              <button type="submit" class="btn btn-sm <?= $mActive ? 'btn-primary' : 'btn-ghost' ?>"><?= $mActive ? 'Active' : 'Paused' ?></button>
                            </form>
                            <form method="post" action="dashboard.php?page=<?= so_e($formPage) ?>" class="inline">
                              <input type="hidden" name="action" value="ai_cmd_del_memory">
                              <input type="hidden" name="memory_id" value="<?= (int)$mem['id'] ?>">
                              <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                              <button type="submit" class="btn btn-sm btn-ghost" aria-label="Delete memory"><?= so_icon('x') ?></button>
                            </form>
                          </div>
                        <?php endif; ?>
                      </li>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </ul>
                <?php if ($isAdmin): ?>
                  <div class="panel-body" style="border-top:1px solid var(--line);">
                    <form method="post" action="dashboard.php?page=<?= so_e($formPage) ?>" class="stack" style="gap:8px;">
                      <input type="hidden" name="action" value="ai_cmd_save_memory">
                      <input type="hidden" name="scope" value="business_fact">
                      <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                      <select class="select" name="category" aria-label="Memory category">
                        <option value="business_profile">business_profile</option>
                        <option value="products_pricing">products_pricing</option>
                        <option value="operations_rules">operations_rules</option>
                        <option value="communication_style">communication_style</option>
                        <option value="approvals_policy">approvals_policy</option>
                        <option value="contacts_channels">contacts_channels</option>
                      </select>
                      <input class="input mono" type="text" name="entity_key" placeholder="Rule key e.g. refund_policy">
                      <input class="input" type="text" name="summary" placeholder="Teach Friday a business rule or fact…" required>
                      <div class="btn-row" style="justify-content:space-between;">
                        <label class="check"><input type="checkbox" name="is_core" value="1" checked> Core Rule</label>
                        <button type="submit" class="btn btn-sm btn-primary">Teach Friday</button>
                      </div>
                    </form>
                  </div>
                <?php endif; ?>
              </section>

              <section class="panel">
                <div class="panel-head"><h2>Cloud Files &amp; Rearranged Vault</h2><small><?= count($files) ?> files</small></div>
                <ul class="list">
                  <?php if (empty($files)): ?>
                    <li><span class="dim">No files uploaded yet. Upload CSV, JSON, PDF, DOCX, or logs for Commander to organize.</span></li>
                  <?php else: ?>
                    <?php foreach ($files as $cf):
                      $cfSt = (string)($cf['status'] ?? 'uploaded');
                      $cfPill = $cfSt === 'rearranged' ? 'pill-ok' : 'pill-info';
                    ?>
                      <li>
                        <div class="list-main">
                          <strong><?= so_e((string)$cf['original_name']) ?> <span class="tag mono"><?= so_e((string)$cf['logical_folder']) ?></span></strong>
                          <span class="cell-sub"><?= so_e((string)($cf['extracted_summary'] ?? '')) ?></span>
                        </div>
                        <div class="btn-row">
                          <span class="pill <?= $cfPill ?>"><?= so_e(ucfirst($cfSt)) ?></span>
                          <a href="api/ai/commander/files/download?id=<?= (int)$cf['id'] ?>" class="btn btn-sm">Download</a>
                        </div>
                      </li>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </ul>
                <?php if ($isAdmin): ?>
                  <div class="panel-body" style="border-top:1px solid var(--line);">
                    <form method="post" action="dashboard.php?page=<?= so_e($formPage) ?>" enctype="multipart/form-data" class="stack" style="gap:8px;">
                      <input type="hidden" name="action" value="ai_cmd_upload_file">
                      <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                      <input class="input" type="file" name="file" required aria-label="Choose file to upload">
                      <div class="field-row">
                        <input class="input mono" type="text" name="folder" value="inbox" placeholder="Folder e.g. inbox, invoices, logs">
                        <button type="submit" class="btn btn-sm btn-primary">+ Upload File to Cloud</button>
                      </div>
                    </form>
                  </div>
                <?php endif; ?>
              </section>

              <section class="panel">
                <div class="panel-head"><h2>24/7 Scheduled Workflows</h2><small><?= count($workflows) ?> saved</small></div>
                <ul class="list">
                  <?php if (empty($workflows)): ?>
                    <li><span class="dim">No recurring workflows yet. Ask Commander to schedule one.</span></li>
                  <?php else: ?>
                    <?php foreach ($workflows as $wf):
                      $wfOn = !empty($wf['is_active']);
                    ?>
                      <li>
                        <div class="list-main">
                          <strong><?= so_e((string)$wf['name']) ?> <span class="tag mono"><?= so_e((string)$wf['schedule_type']) ?> <?= so_e((string)($wf['run_time_cat'] ?? '')) ?></span></strong>
                          <span class="cell-sub"><?= so_e(mb_substr((string)$wf['instruction_prompt'], 0, 90)) ?></span>
                          <?php if (!empty($wf['last_run_at'])): ?>
                            <span class="cell-sub mono">Last: <?= so_e((string)$wf['last_run_at']) ?></span>
                          <?php endif; ?>
                        </div>
                        <?php if ($isAdmin): ?>
                          <div class="btn-row">
                            <form method="post" action="dashboard.php?page=<?= so_e($formPage) ?>" class="inline">
                              <input type="hidden" name="action" value="ai_cmd_toggle_workflow">
                              <input type="hidden" name="workflow_id" value="<?= (int)$wf['id'] ?>">
                              <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                              <button type="submit" class="btn btn-sm <?= $wfOn ? 'btn-primary' : 'btn-ghost' ?>"><?= $wfOn ? 'On' : 'Off' ?></button>
                            </form>
                            <form method="post" action="dashboard.php?page=<?= so_e($formPage) ?>" class="inline">
                              <input type="hidden" name="action" value="ai_cmd_del_workflow">
                              <input type="hidden" name="workflow_id" value="<?= (int)$wf['id'] ?>">
                              <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                              <button type="submit" class="btn btn-sm btn-ghost" aria-label="Delete workflow"><?= so_icon('x') ?></button>
                            </form>
                          </div>
                        <?php endif; ?>
                      </li>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </ul>
              </section>

              <section class="panel">
                <div class="panel-head"><h2>Connected Apps &amp; Channels</h2><small><?= count($connections) ?> bridges</small></div>
                <ul class="list">
                  <?php foreach ($connections as $conn):
                    $cOn = !empty($conn['is_enabled']);
                  ?>
                    <li>
                      <div class="list-main">
                        <strong><?= so_e((string)$conn['display_name']) ?></strong>
                        <span class="cell-sub mono"><?= so_e((string)$conn['provider']) ?></span>
                      </div>
                      <?php if ($isAdmin): ?>
                        <form method="post" action="dashboard.php?page=<?= so_e($formPage) ?>" class="inline">
                          <input type="hidden" name="action" value="ai_cmd_toggle_connection">
                          <input type="hidden" name="provider" value="<?= so_e((string)$conn['provider']) ?>">
                          <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                          <button type="submit" class="btn btn-sm <?= $cOn ? 'btn-primary' : 'btn-ghost' ?>"><?= $cOn ? 'Enabled' : 'Disabled' ?></button>
                        </form>
                      <?php else: ?>
                        <span class="pill <?= $cOn ? 'pill-ok' : 'pill-dead' ?>"><?= $cOn ? 'Enabled' : 'Disabled' ?></span>
                      <?php endif; ?>
                    </li>
                  <?php endforeach; ?>
                </ul>
              </section>

              <section class="panel">
                <div class="panel-head"><h2>Tool Autonomy Matrix</h2><small><?= count($policies) ?> tools</small></div>
                <ul class="list">
                  <?php foreach ($policies as $pol):
                    $isAuto = ($pol['autonomy_mode'] ?? 'auto_execute') === 'auto_execute';
                  ?>
                    <li>
                      <div class="list-main">
                        <strong class="mono"><?= so_e($pol['tool_name']) ?></strong>
                        <span class="cell-sub"><?= so_e($pol['description']) ?></span>
                      </div>
                      <?php if ($isAdmin): ?>
                        <form method="post" action="dashboard.php?page=<?= so_e($formPage) ?>" class="inline">
                          <input type="hidden" name="action" value="ai_cmd_toggle_policy">
                          <input type="hidden" name="tool_name" value="<?= so_e($pol['tool_name']) ?>">
                          <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                          <button type="submit" class="btn btn-sm <?= $isAuto ? 'btn-ghost' : 'btn-primary' ?>"><?= $isAuto ? 'Auto' : 'Confirm' ?></button>
                        </form>
                      <?php else: ?>
                        <span class="pill <?= $isAuto ? 'pill-ok' : 'pill-warn' ?>"><?= $isAuto ? 'Auto' : 'Confirm' ?></span>
                      <?php endif; ?>
                    </li>
                  <?php endforeach; ?>
                </ul>
              </section>
            </aside>
          </div>
          <?php if (!$embed): ?>
        </div>
          <?php endif; ?>
        <?php
        return (string)ob_get_clean();
    }

    public static function renderMobileApp(array $devices, array $apkInfo, int $unreadAlerts, bool $isAdmin, string $csrfToken, ?array $pairResult = null): string
    {
        ob_start();
        $activeCount = count(array_filter($devices, fn($d) => ($d['status'] ?? '') === 'active'));
        $apkExists = !empty($apkInfo['exists']);
        ?>
        <section class="strip" aria-label="Mobile Commander summary">
          <div class="strip-item">
            <span class="strip-label"><span class="dot <?= $activeCount > 0 ? 'dot-ok' : 'dot-dead' ?>"></span>Paired Devices</span>
            <div class="strip-value is-info"><?= $activeCount ?> / <?= count($devices) ?></div>
            <div class="strip-sub">Active Android bearers</div>
          </div>
          <div class="strip-item">
            <span class="strip-label"><span class="dot <?= $unreadAlerts > 0 ? 'dot-warn' : 'dot-ok' ?>"></span>Mobile Push Alerts</span>
            <div class="strip-value <?= $unreadAlerts > 0 ? 'is-warn' : 'is-ok' ?>"><?= $unreadAlerts ?></div>
            <div class="strip-sub">Queued for WorkManager poll</div>
          </div>
          <div class="strip-item">
            <span class="strip-label"><span class="dot <?= $apkExists ? 'dot-ok' : 'dot-warn' ?>"></span>Android APK</span>
            <div class="strip-value"><?= so_e((string)($apkInfo['version'] ?? 'v1.0.0')) ?></div>
            <div class="strip-sub"><?= $apkExists ? so_e(number_format(((int)$apkInfo['size_bytes']) / 1048576, 2)) . ' MB ready' : 'Ready to build via Gradle' ?></div>
          </div>
        </section>

        <div class="content">
          <div class="cmd-grid">
            <section class="panel">
              <div class="panel-head"><h2>QR Code &amp; Deep-Link Pairing</h2><small>15-minute single-use token</small></div>
              <div class="panel-body">
                <?php if ($isAdmin): ?>
                  <form method="post" action="dashboard.php?page=ai_mobile" class="cmd-compose-row" style="margin-bottom:16px;">
                    <input type="hidden" name="action" value="ai_mob_pair_create">
                    <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                    <label for="mob-dev-name" class="sr-only">Device Label</label>
                    <input class="input" type="text" id="mob-dev-name" name="device_name" placeholder="Device label e.g. Ali Redmi Note 14 Pro" required>
                    <button type="submit" class="btn btn-primary">Generate Pairing QR</button>
                  </form>
                <?php endif; ?>

                <?php if ($pairResult): ?>
                  <div class="alert alert-info" style="align-items:flex-start; gap:18px; flex-wrap:wrap;">
                    <div style="background:#FFFFFF; padding:8px; border-radius:6px; line-height:0;">
                      <?= $pairResult['qr_svg'] ?>
                    </div>
                    <div style="flex:1; min-width:240px;">
                      <strong>Scan QR with SpectraOps Commander</strong>
                      <div class="cell-sub" style="margin-top:4px;">Device: <span class="mono"><?= so_e((string)$pairResult['device_name']) ?></span> · Expires: <span class="mono"><?= so_e((string)$pairResult['expires_at']) ?> UTC</span></div>
                      <div class="cell-sub" style="margin-top:6px;">Fallback Pairing Code: <strong class="mono"><?= so_e((string)$pairResult['pairing_code']) ?></strong></div>
                      <div class="token-row" style="margin-top:10px;">
                        <input type="text" class="input mono" id="mob-deep-link" readonly value="<?= so_e((string)$pairResult['deep_link']) ?>">
                        <button type="button" class="btn btn-sm" data-copy="#mob-deep-link">Copy Link</button>
                      </div>
                    </div>
                  </div>
                <?php else: ?>
                  <p class="dim">Generate a pairing QR code to connect a new Android phone via Bearer token (<span class="mono">spc_mob_...</span>). Tokens are SHA-256 hashed on disk and shown only once.</p>
                <?php endif; ?>
              </div>
            </section>

            <aside class="hf-side">
              <section class="panel">
                <div class="panel-head"><h2>Android APK Distribution</h2><small><?= so_e((string)($apkInfo['version'] ?? 'v1.0.0')) ?></small></div>
                <div class="panel-body stack" style="gap:10px;">
                  <?php if ($apkExists): ?>
                    <div class="cell-sub">SHA-256: <span class="mono" style="word-break:break-all;"><?= so_e((string)($apkInfo['sha256'] ?? '')) ?></span></div>
                    <a href="api/ai/mobile/download-apk" class="btn btn-primary">Download SpectraOps-Commander.apk</a>
                  <?php else: ?>
                    <div class="alert alert-warning">
                      <div>
                        <strong>APK Not Compiled Yet</strong>
                        <div class="cell-sub" style="margin-top:4px;">Build the native Kotlin project in <span class="mono">android-commander/</span> to publish <span class="mono">storage/releases/SpectraOps-Commander.apk</span>.</div>
                      </div>
                    </div>
                  <?php endif; ?>
                  <div class="codeblock mono" style="font-size:12px;">cd android-commander &amp;&amp; .\gradlew assembleRelease</div>
                </div>
              </section>
            </aside>
          </div>

          <section class="panel" style="margin-top:16px;">
            <div class="panel-head"><h2>Paired Mobile Devices</h2><small><?= count($devices) ?> total</small></div>
            <div class="table-wrap">
              <table class="table">
                <thead>
                  <tr>
                    <th scope="col">Device Name</th>
                    <th scope="col">Token Prefix</th>
                    <th scope="col">App Version</th>
                    <th scope="col">Last Seen</th>
                    <th scope="col">Last IP</th>
                    <th scope="col">Status</th>
                    <th scope="col" class="col-actions"><span class="sr-only">Action</span></th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (empty($devices)): ?>
                    <tr><td colspan="7" class="dim">No mobile devices paired yet.</td></tr>
                  <?php else: ?>
                    <?php foreach ($devices as $d):
                      $st = (string)($d['status'] ?? 'pending_pair');
                      $pill = $st === 'active' ? 'pill-ok' : ($st === 'pending_pair' ? 'pill-warn' : 'pill-crit');
                    ?>
                      <tr>
                        <td><strong><?= so_e((string)$d['device_name']) ?></strong></td>
                        <td class="mono"><?= so_e((string)$d['token_prefix']) ?></td>
                        <td class="mono"><?= so_e((string)($d['app_version'] ?: '—')) ?></td>
                        <td class="mono"><?= so_e((string)($d['last_seen_at'] ?: 'Never')) ?></td>
                        <td class="mono"><?= so_e((string)($d['last_ip'] ?: '—')) ?></td>
                        <td><span class="pill <?= $pill ?>"><?= so_e($st) ?></span></td>
                        <td class="col-actions">
                          <?php if ($isAdmin && $st !== 'revoked'): ?>
                            <form method="post" action="dashboard.php?page=ai_mobile" class="inline">
                              <input type="hidden" name="action" value="ai_mob_revoke">
                              <input type="hidden" name="device_id" value="<?= (int)$d['id'] ?>">
                              <input type="hidden" name="csrf_token" value="<?= so_e($csrfToken) ?>">
                              <button type="submit" class="btn btn-sm btn-danger" data-confirm="Revoke mobile API access for <?= so_e((string)$d['device_name']) ?>?">Revoke Access</button>
                            </form>
                          <?php endif; ?>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </section>
        </div>
        <?php
        return (string)ob_get_clean();
    }
}
