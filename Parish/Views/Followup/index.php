<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>

<?php
$canViewVisitors   = !empty($can_view_visitors);
$canCreateVisitors = !empty($can_create_visitors);
$canViewReports    = !empty($can_view_reports);
$canViewFollowup   = !empty($can_view_followup);

$pendingFollowups   = (int) ($pending_followups ?? 0);
$inProgressCount    = (int) ($in_progress_count ?? 0);
$dueTodayTasksCount = (int) ($due_today_tasks_count ?? 0);
$pendingTasksCount  = (int) ($pending_tasks_count ?? 0);
$completedThisMonth = (int) ($completed_this_month ?? 0);
$sequenceCount      = (int) ($sequence_count ?? 0);

$pendingTasks      = is_array($pending_tasks ?? null) ? $pending_tasks : [];
$recentVisitors    = is_array($recent_visitors ?? null) ? $recent_visitors : [];
$recentProgressMap = is_array($recent_progress_map ?? null) ? $recent_progress_map : [];
$todayYmd          = date('Y-m-d');

$renderKpiTile = static function (
    int $value,
    string $label,
    string $color,
    string $href = ''
): string {
    $inner = '<div class="card stat-card ' . esc($color, 'attr') . ' h-100 mb-0">'
        . '<div class="card-body d-flex flex-column justify-content-between">'
        . '<span class="small text-muted">' . esc($label) . '</span>'
        . '<h3 class="mb-0 mt-1">' . number_format($value) . '</h3>'
        . '</div>'
        . '</div>';

    if ($href !== '') {
        return '<a href="' . esc($href, 'attr') . '" class="text-decoration-none text-body d-block h-100">' . $inner . '</a>';
    }

    return $inner;
};
?>

<?php if (!empty($default_followup_sequence_missing)): ?>
    <div class="card stat-card warning mb-3" role="alert">
        <div class="card-body py-2 px-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div class="d-flex align-items-center gap-2">
                <i class="bi bi-exclamation-triangle text-warning fs-5" aria-hidden="true"></i>
                <strong><?= esc(lang('Visitors.noDefaultFollowupSequence')) ?></strong>
            </div>
            <?php if ($canViewFollowup): ?>
                <a href="<?= base_url('followup-workflow/sequences') ?>" class="btn btn-sm btn-outline-warning">
                    <i class="bi bi-gear me-1" aria-hidden="true"></i><?= esc(lang('Visitors.manageFollowupSequences')) ?>
                </a>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<div class="d-flex justify-content-start align-items-center flex-wrap gap-2 mb-3">
    <?php if ($canViewFollowup): ?>
        <a href="<?= base_url('followup-workflow/tasks') ?>" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-list-task me-1" aria-hidden="true"></i><?= esc(lang('Visitors.hubLinkCallTasks')) ?>
        </a>
        <a href="<?= base_url('followup-workflow/sequences') ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-diagram-3 me-1" aria-hidden="true"></i><?= esc(lang('Visitors.hubLinkSequences')) ?>
        </a>
        <a href="<?= base_url('followup-workflow/templates') ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i><?= esc(lang('Visitors.hubLinkTemplates')) ?>
        </a>
    <?php endif; ?>
    <?php if ($canCreateVisitors): ?>
        <a href="<?= base_url('visitors/create') ?>" class="btn btn-outline-success btn-sm">
            <i class="bi bi-person-plus me-1" aria-hidden="true"></i><?= esc(lang('Visitors.hubLinkAddVisitor')) ?>
        </a>
        <a href="<?= base_url('visitors/import') ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-upload me-1" aria-hidden="true"></i><?= esc(lang('Visitors.hubLinkImport')) ?>
        </a>
    <?php endif; ?>
    <?php if ($canViewVisitors): ?>
        <a href="<?= base_url('visitors') ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-people me-1" aria-hidden="true"></i><?= esc(lang('Visitors.hubLinkAllVisitors')) ?>
        </a>
    <?php endif; ?>
    <?php if ($canViewReports): ?>
        <a href="<?= base_url('visitors/reports/followup-completion') ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-bar-chart-line me-1" aria-hidden="true"></i><?= esc(lang('Visitors.hubLinkCompletionReport')) ?>
        </a>
    <?php endif; ?>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-md-4 col-xl-2">
        <?= $renderKpiTile(
            $pendingFollowups,
            lang('Visitors.hubKpiNotFollowedUp'),
            'warning',
            $canViewVisitors ? base_url('visitors?followup_stage=pending') : ''
        ) ?>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <?= $renderKpiTile(
            $inProgressCount,
            lang('Visitors.hubKpiFollowupInProgress'),
            'primary',
            $canViewVisitors ? base_url('visitors?followup_stage=inprogress') : ''
        ) ?>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <?= $renderKpiTile(
            $dueTodayTasksCount,
            lang('Dashboard.callTasksToday'),
            'info',
            $canViewFollowup ? base_url('followup-workflow/tasks?status=pending&type=call') : ''
        ) ?>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <?= $renderKpiTile(
            $pendingTasksCount,
            lang('Visitors.hubKpiPendingCalls'),
            $pendingTasksCount > 0 ? 'danger' : 'secondary',
            $canViewFollowup ? base_url('followup-workflow/tasks?status=pending') : ''
        ) ?>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <?= $renderKpiTile(
            $completedThisMonth,
            lang('Dashboard.followupCompletedMonthShort'),
            'success',
            $canViewFollowup ? base_url('followup-workflow/tasks?status=completed') : ''
        ) ?>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <?= $renderKpiTile(
            $sequenceCount,
            lang('Visitors.hubKpiActiveSequences'),
            'info',
            $canViewFollowup ? base_url('followup-workflow/sequences') : ''
        ) ?>
    </div>
</div>

<div class="row g-4">
    <div class="<?= $canViewVisitors ? 'col-lg-6' : 'col-12' ?>">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="mb-0"><i class="bi bi-list-task me-1" aria-hidden="true"></i><?= esc(lang('Visitors.hubLinkCallTasks')) ?></h5>
                <?php if ($canViewFollowup): ?>
                    <a href="<?= base_url('followup-workflow/tasks') ?>" class="btn btn-sm btn-outline-primary"><?= esc(lang('App.viewAll')) ?></a>
                <?php endif; ?>
            </div>
            <div class="card-body p-0">
                <?php if (empty($pendingTasks)): ?>
                    <p class="text-muted text-center py-4 mb-0"><?= esc(lang('Visitors.callTasksEmpty')) ?></p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th scope="col"><?= esc(lang('Visitors.callTasksColVisitor')) ?></th>
                                    <th scope="col"><?= esc(lang('Visitors.callTasksColType')) ?></th>
                                    <th scope="col"><?= esc(lang('App.colDate')) ?></th>
                                    <th scope="col"><?= esc(lang('App.colStatus')) ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($pendingTasks as $task): ?>
                                    <?php
                                    $taskName = trim((string) ($task['first_name'] ?? '') . ' ' . (string) ($task['last_name'] ?? ''));
                                    if ($taskName === '') {
                                        $taskName = '-';
                                    }
                                    $taskType = ($task['task_type'] ?? 'call') === 'manual' ? 'manual' : 'call';
                                    $typeLabel = $taskType === 'manual' ? lang('Visitors.callTasksTypeManual') : lang('Visitors.callTasksTypeCall');
                                    $typeColor = $taskType === 'manual' ? 'info' : 'primary';
                                    $scheduledDate = (string) ($task['scheduled_date'] ?? '');
                                    $isOverdue = $scheduledDate !== '' && $scheduledDate < $todayYmd;
                                    $isDueToday = $scheduledDate === $todayYmd;
                                    $statusColor = $isOverdue ? 'warning' : ($isDueToday ? 'info' : 'secondary');
                                    $statusLabel = $isOverdue
                                        ? lang('Dashboard.taskOverdueBadge')
                                        : ($isDueToday ? lang('Dashboard.taskDueTodayBadge') : lang('Visitors.statusPending'));
                                    ?>
                                    <tr>
                                        <td>
                                            <div class="fw-semibold small"><?= esc($taskName) ?></div>
                                            <?php if ($taskType === 'manual' && !empty($task['title'])): ?>
                                                <div class="text-muted ui-fs-xs"><?= esc((string) $task['title']) ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge border border-<?= esc($typeColor, 'attr') ?> text-<?= esc($typeColor, 'attr') ?> fw-normal">
                                                <?= esc($typeLabel) ?>
                                            </span>
                                        </td>
                                        <td><?= esc($scheduledDate !== '' ? $scheduledDate : '-') ?></td>
                                        <td>
                                            <span class="badge border border-<?= esc($statusColor, 'attr') ?> text-<?= esc($statusColor, 'attr') ?> fw-normal">
                                                <?= esc($statusLabel) ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($canViewVisitors): ?>
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h5 class="mb-0"><i class="bi bi-people me-1" aria-hidden="true"></i><?= esc(lang('Visitors.pageTitle')) ?></h5>
                    <a href="<?= base_url('visitors') ?>" class="btn btn-sm btn-outline-primary"><?= esc(lang('App.viewAll')) ?></a>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($recentVisitors)): ?>
                        <p class="text-muted text-center py-4 mb-0"><?= esc(lang('Visitors.noVisitorsFound')) ?></p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th scope="col"><?= esc(lang('Visitors.colName')) ?></th>
                                        <th scope="col"><?= esc(lang('Visitors.colVisitDate')) ?></th>
                                        <th scope="col"><?= esc(lang('Visitors.colStatus')) ?></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($recentVisitors as $visitor): ?>
                                        <?php
                                        $visitorId = (int) ($visitor['id'] ?? 0);
                                        $visitorName = trim((string) ($visitor['first_name'] ?? '') . ' ' . (string) ($visitor['last_name'] ?? ''));
                                        if ($visitorName === '') {
                                            $visitorName = '-';
                                        }
                                        $prog = $recentProgressMap[(int) ($visitor['person_id'] ?? 0)] ?? null;
                                        if (!empty($visitor['converted_to_member_at'])) {
                                            $visitorStatusColor = 'success';
                                            $visitorStatusLabel = lang('Visitors.statusConverted');
                                        } elseif (!empty($visitor['followed_up'])) {
                                            $visitorStatusColor = 'success';
                                            $visitorStatusLabel = lang('Visitors.statusFollowedUp');
                                        } elseif ($prog && $prog['done'] > 0 && $prog['pending'] > 0) {
                                            $visitorStatusColor = 'primary';
                                            $visitorStatusLabel = lang('Visitors.followupInProgress');
                                        } else {
                                            $visitorStatusColor = 'warning';
                                            $visitorStatusLabel = lang('Visitors.statusPending');
                                        }
                                        ?>
                                        <tr>
                                            <td>
                                                <a href="<?= base_url('visitors/view/' . $visitorId) ?>" class="text-decoration-none">
                                                    <?= esc($visitorName) ?>
                                                </a>
                                            </td>
                                            <td><?= esc((string) ($visitor['visit_date'] ?? '-')) ?></td>
                                            <td>
                                                <span class="badge border border-<?= esc($visitorStatusColor, 'attr') ?> text-<?= esc($visitorStatusColor, 'attr') ?> fw-normal">
                                                    <?= esc($visitorStatusLabel) ?>
                                                </span>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<?= $this->endSection() ?>
