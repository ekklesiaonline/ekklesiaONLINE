<?= $this->extend('layouts/main') ?>

<?= $this->section('styles') ?>
<style {csp-style-nonce}>
    .parish-kpi-link:hover .parish-kpi-value,
    .parish-kpi-link:focus-visible .parish-kpi-value {
        text-decoration: underline;
    }

    .parish-kpi-sub {
        border-top: 1px solid var(--app-border);
    }

    .parish-triage-tabs .btn.active {
        border-color: var(--bs-primary);
        color: var(--bs-primary);
        background-color: var(--app-surface);
    }

    .tabular-nums {
        font-variant-numeric: tabular-nums;
    }
</style>
<?= $this->endSection() ?>

<?= $this->section('content') ?>

<?php
$locale = service('request')->getLocale() ?: config('App')->defaultLocale;
$formatLocalizedDate = static function (?string $value, string $pattern, string $locale): string {
    if ($value === null || trim($value) === '') {
        return '-';
    }
    $timestamp = strtotime($value);
    if ($timestamp === false) {
        return (string) $value;
    }
    if (class_exists(\IntlDateFormatter::class)) {
        $formatter = new \IntlDateFormatter($locale, \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE, date_default_timezone_get());
        $formatter->setPattern($pattern);
        $formatted = $formatter->format($timestamp);
        if (is_string($formatted) && $formatted !== '') {
            return $formatted;
        }
    }
    return date('Y-m-d', $timestamp);
};

$now = new \DateTimeImmutable('now');
$weekStart = $now->modify('monday this week');
$weekEnd = $weekStart->modify('+6 days');
$weekSpanLabel = $formatLocalizedDate($weekStart->format('Y-m-d'), 'MMM d', $locale)
    . ' – '
    . $formatLocalizedDate($weekEnd->format('Y-m-d'), 'MMM d', $locale);
$currentMonthShort = $formatLocalizedDate($now->format('Y-m-d'), 'MMM', $locale);

$totalPeopleCount = (int) ($total_people ?? 0);
$totalMembersCount = (int) ($total_members ?? 0);
$goodStandingCount = (int) ($good_standing_members ?? 0);
$goodStandingPct = $totalMembersCount > 0
    ? number_format(($goodStandingCount / $totalMembersCount) * 100, 1) . '%'
    : '';

$canModerateRegs = !empty($can_moderate_registrations);
$pendingRegCount = (int) ($pending_registrations_count ?? 0);
$pendingRegRows = is_array($pending_registrations ?? null) ? $pending_registrations : [];

$canViewFollowup = !empty($can_view_followup);
$pendingCallTasksTodayCount = (int) ($pending_call_tasks_today_count ?? 0);
$pendingCallTasksToday = is_array($pending_call_tasks_today ?? null) ? $pending_call_tasks_today : [];

$kpiColClass = $canViewFollowup ? 'col-12 col-sm-6 col-xl-3' : 'col-12 col-sm-6 col-xl-4';
$showBottomRow = $canViewFollowup || $canModerateRegs;
$triageColClass = $canViewFollowup ? 'col-12 col-lg-5' : 'col-12';

$todayYmd = date('Y-m-d');
$canViewServices = auth()->user() !== null && auth()->user()->can('service.view');
?>

<?php if ($canModerateRegs && $pendingRegCount > 0): ?>
    <div class="card stat-card warning mb-3" role="alert">
        <div class="card-body py-2 px-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div class="d-flex align-items-center gap-2 min-w-0">
                <i class="bi bi-exclamation-triangle text-warning fs-5 flex-shrink-0" aria-hidden="true"></i>
                <div class="small text-truncate">
                    <strong><?= esc(lang('Dashboard.pendingRegistrationsTitle')) ?> (<?= $pendingRegCount ?>)</strong>
                    <span class="text-muted ms-1">— <?= esc(lang('Dashboard.parishPendingRegistrationsAlert')) ?></span>
                </div>
            </div>
            <a href="<?= base_url('people#pendingRegistrationsCard') ?>" class="btn btn-sm btn-outline-primary flex-shrink-0">
                <?= esc(lang('Dashboard.reviewRegistrationsBtn')) ?>
            </a>
        </div>
    </div>
<?php endif; ?>

<?php if (!empty($default_followup_sequence_missing)): ?>
    <div class="card stat-card warning mb-3" role="alert">
        <div class="card-body py-2 px-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div class="d-flex align-items-center gap-2 min-w-0">
                <i class="bi bi-exclamation-triangle text-warning fs-5 flex-shrink-0" aria-hidden="true"></i>
                <strong class="small"><?= esc(lang('Visitors.noDefaultFollowupSequence')) ?></strong>
            </div>
            <a href="<?= base_url('followup-workflow/sequences') ?>" class="btn btn-sm btn-outline-warning flex-shrink-0">
                <i class="bi bi-gear me-1" aria-hidden="true"></i><?= esc(lang('Visitors.manageFollowupSequences')) ?>
            </a>
        </div>
    </div>
<?php endif; ?>

<!-- Paired Stewardship KPI Cards -->
<section aria-label="<?= esc(lang('Dashboard.parishMembers'), 'attr') ?>" class="row g-3 mb-3">
    <div class="<?= $kpiColClass ?>">
        <div class="card stat-card primary h-100 mb-0">
            <div class="card-body py-2 px-3 d-flex flex-column justify-content-between gap-2">
                <a href="<?= base_url('people') ?>" class="parish-kpi-link text-decoration-none text-body d-block">
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="small text-muted"><?= esc(lang('Dashboard.totalPeople')) ?></span>
                        <i class="bi bi-people text-primary" aria-hidden="true"></i>
                    </div>
                    <span class="h3 mb-0 tabular-nums parish-kpi-value"><?= number_format($totalPeopleCount) ?></span>
                </a>
                <a href="<?= base_url('families') ?>" class="parish-kpi-link parish-kpi-sub pt-2 d-flex justify-content-between align-items-center text-decoration-none text-body small">
                    <span class="text-muted"><?= esc(lang('Dashboard.totalFamilies')) ?></span>
                    <span class="fw-semibold tabular-nums parish-kpi-value"><?= number_format((int) ($total_families ?? 0)) ?></span>
                </a>
            </div>
        </div>
    </div>

    <div class="<?= $kpiColClass ?>">
        <div class="card stat-card success h-100 mb-0">
            <div class="card-body py-2 px-3 d-flex flex-column justify-content-between gap-2">
                <a href="<?= base_url('members') ?>" class="parish-kpi-link text-decoration-none text-body d-block">
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="small text-muted"><?= esc(lang('Dashboard.membersLabel')) ?></span>
                        <i class="bi bi-person-check text-success" aria-hidden="true"></i>
                    </div>
                    <div class="d-flex align-items-baseline flex-wrap gap-2">
                        <span class="h3 mb-0 tabular-nums parish-kpi-value"><?= number_format($totalMembersCount) ?></span>
                        <small class="text-muted"><?= esc(lang('Dashboard.inLeadership', [number_format((int) ($leadership_members ?? 0))])) ?></small>
                    </div>
                </a>
                <a href="<?= base_url('standing') ?>" class="parish-kpi-link parish-kpi-sub pt-2 d-flex justify-content-between align-items-center text-decoration-none text-body small">
                    <span class="text-muted"><?= esc(lang('Dashboard.goodStanding')) ?></span>
                    <span class="fw-semibold text-success tabular-nums parish-kpi-value text-nowrap">
                        <?= number_format($goodStandingCount) ?><?= $goodStandingPct !== '' ? ' · ' . esc($goodStandingPct) : '' ?>
                    </span>
                </a>
            </div>
        </div>
    </div>

    <div class="<?= $kpiColClass ?>">
        <div class="card stat-card info h-100 mb-0">
            <div class="card-body py-2 px-3 d-flex flex-column justify-content-between gap-2">
                <div>
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="small text-muted"><?= esc(lang('Dashboard.birthdaysThisWeek')) ?></span>
                        <i class="bi bi-cake2 text-info" aria-hidden="true"></i>
                    </div>
                    <div class="d-flex align-items-baseline flex-wrap gap-2">
                        <span class="h3 mb-0 tabular-nums"><?= number_format((int) ($birthdays_this_week ?? 0)) ?></span>
                        <small class="text-muted"><?= esc($weekSpanLabel) ?></small>
                    </div>
                </div>
                <a href="<?= base_url('events') ?>" class="parish-kpi-link parish-kpi-sub pt-2 d-flex justify-content-between align-items-center text-decoration-none text-body small">
                    <span class="text-muted"><?= esc(lang('Dashboard.eventsThisMonth')) ?></span>
                    <span class="fw-semibold tabular-nums parish-kpi-value text-nowrap"><?= number_format((int) ($events_this_month ?? 0)) ?> · <?= esc($currentMonthShort) ?></span>
                </a>
            </div>
        </div>
    </div>

    <?php if ($canViewFollowup): ?>
        <div class="<?= $kpiColClass ?>">
            <div class="card stat-card warning h-100 mb-0">
                <div class="card-body py-2 px-3 d-flex flex-column justify-content-between gap-2">
                    <a href="<?= base_url('followup-workflow/tasks?status=pending&type=call') ?>" class="parish-kpi-link text-decoration-none text-body d-block">
                        <div class="d-flex justify-content-between align-items-center">
                            <span class="small text-muted"><?= esc(lang('Dashboard.callTasksToday')) ?></span>
                            <i class="bi bi-telephone text-warning" aria-hidden="true"></i>
                        </div>
                        <span class="h3 mb-0 tabular-nums parish-kpi-value" id="kpiCallTasksToday"><?= number_format($pendingCallTasksTodayCount) ?></span>
                    </a>
                    <a href="<?= base_url('visitors?followup_stage=pending') ?>" class="parish-kpi-link parish-kpi-sub pt-2 d-flex justify-content-between align-items-center text-decoration-none text-body small">
                        <span class="text-muted"><?= esc(lang('Dashboard.followupPendingShort')) ?></span>
                        <span class="fw-semibold tabular-nums parish-kpi-value" id="kpiPendingFollowups"><?= number_format((int) ($pending_visitor_followups ?? 0)) ?></span>
                    </a>
                </div>
            </div>
        </div>
    <?php endif; ?>
</section>

<!-- Worship Attendance & Recent Services -->
<section aria-label="<?= esc(lang('Dashboard.parishSundayAttendanceTitle'), 'attr') ?>" class="row g-3 mb-3">
    <div class="col-12 col-lg-7">
        <div class="card h-100 mb-0">
            <div class="card-header py-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h5 class="mb-0">
                        <i class="bi bi-graph-up-arrow me-1" aria-hidden="true"></i><?= esc(lang('Dashboard.parishSundayAttendanceTitle')) ?>
                    </h5>
                    <small class="text-muted"><?= esc(lang('Dashboard.parishSundayAttendanceSubtitle')) ?></small>
                </div>
            </div>
            <div class="card-body py-2 px-3 d-flex flex-column justify-content-center">
                <?php if (empty($sunday_attendance_has_data)): ?>
                    <div class="personal-empty-state mb-2">
                        <i class="bi bi-graph-up" aria-hidden="true"></i>
                        <div class="small text-muted"><?= esc(lang('Dashboard.diocesanSundayAttendanceNoDataForPeriod')) ?></div>
                    </div>
                <?php endif; ?>
                <div class="ui-h-220px ui-max-h-220px">
                    <canvas id="parishAttendanceChart"></canvas>
                </div>
            </div>
        </div>
    </div>

    <div class="col-12 col-lg-5">
        <div class="card h-100 mb-0">
            <div class="card-header py-2 d-flex justify-content-between align-items-center gap-2">
                <h5 class="mb-0">
                    <i class="bi bi-calendar-event me-1" aria-hidden="true"></i><?= esc(lang('Dashboard.recentServices')) ?>
                </h5>
                <?php if ($canViewServices): ?>
                    <a href="<?= base_url('services') ?>" class="btn btn-sm btn-outline-secondary"><?= esc(lang('App.viewAll')) ?></a>
                <?php endif; ?>
            </div>
            <div class="card-body p-0">
                <?php if (!empty($recent_services)): ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th scope="col" class="ps-3"><?= esc(lang('App.colDate')) ?></th>
                                    <th scope="col"><?= esc(lang('Dashboard.colService')) ?></th>
                                    <th scope="col" class="text-end pe-3"><?= esc(lang('Dashboard.colAttendComm')) ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recent_services as $service): ?>
                                    <tr>
                                        <td class="text-muted small text-nowrap tabular-nums ps-3">
                                            <?= esc($formatLocalizedDate((string) ($service['service_date'] ?? ''), 'MMM d, y', $locale)) ?>
                                        </td>
                                        <td class="small"><?= esc($service['service'] ?? '-') ?></td>
                                        <td class="text-end fw-semibold small text-nowrap tabular-nums pe-3">
                                            <?= (int) ($service['total_attended'] ?? 0) ?> / <?= (int) ($service['total_communicants'] ?? 0) ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="p-3">
                        <div class="personal-empty-state">
                            <i class="bi bi-calendar-x" aria-hidden="true"></i>
                            <div class="small text-muted"><?= esc(lang('Dashboard.noRecentServices')) ?></div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

<!-- Pastoral Follow-Up & Today's Triage -->
<?php if ($showBottomRow): ?>
    <section aria-label="<?= esc(lang('Dashboard.todaysTriageTitle'), 'attr') ?>" class="row g-3 mb-4">
        <?php if ($canViewFollowup): ?>
            <div class="col-12 col-lg-7" id="followupStatsSection">
                <div class="card h-100 mb-0">
                    <div class="card-header py-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div class="d-flex align-items-center gap-2 min-w-0">
                            <h5 class="mb-0 text-truncate"><?= esc(lang('Dashboard.followupOverviewTitle')) ?></h5>
                            <div id="fuSpinner" class="spinner-border spinner-border-sm text-secondary d-none flex-shrink-0" role="status" aria-hidden="true"></div>
                            <span class="badge rounded-pill border border-secondary text-secondary fw-normal flex-shrink-0 tabular-nums" id="fusFailedMsgsBadge">
                                <?= esc(lang('Dashboard.followupFailedBadge7d', [0])) ?>
                            </span>
                        </div>
                        <a href="<?= base_url('visitors?followup_stage=pending') ?>" class="btn btn-sm btn-outline-primary flex-shrink-0">
                            <?= esc(lang('Dashboard.openFollowupQueueBtn')) ?>
                        </a>
                    </div>
                    <div class="card-body py-2 px-3 d-flex flex-column justify-content-between gap-2">
                        <div class="row g-2">
                            <div class="col-6 col-sm-3">
                                <a href="<?= base_url('visitors?followup_stage=pending') ?>" class="text-decoration-none text-body d-block h-100">
                                    <div class="px-2 py-1 rounded border stat-card warning bg-body-tertiary h-100">
                                        <div class="ui-fs-xs text-muted"><?= esc(lang('Dashboard.followupPendingShort')) ?></div>
                                        <div class="h5 mb-0 mt-1 tabular-nums" id="fusPendingFollowup"><?= number_format((int) ($pending_visitor_followups ?? 0)) ?></div>
                                    </div>
                                </a>
                            </div>
                            <div class="col-6 col-sm-3">
                                <a href="<?= base_url('followup-workflow/tasks?status=pending&type=call') ?>" class="text-decoration-none text-body d-block h-100">
                                    <div class="px-2 py-1 rounded border stat-card primary bg-body-tertiary h-100">
                                        <div class="ui-fs-xs text-muted"><?= esc(lang('Dashboard.callTasksToday')) ?></div>
                                        <div class="h5 mb-0 mt-1 tabular-nums" id="fusPendingCallsCount"><?= number_format($pendingCallTasksTodayCount) ?></div>
                                    </div>
                                </a>
                            </div>
                            <div class="col-6 col-sm-3">
                                <a href="<?= base_url('followup-workflow/tasks?status=completed') ?>" class="text-decoration-none text-body d-block h-100">
                                    <div class="px-2 py-1 rounded border stat-card success bg-body-tertiary h-100">
                                        <div class="ui-fs-xs text-muted"><?= esc(lang('Dashboard.followupCompletedMonthShort')) ?></div>
                                        <div class="h5 mb-0 mt-1 tabular-nums"><?= number_format((int) ($done_followups_this_month_admins ?? 0)) ?></div>
                                    </div>
                                </a>
                            </div>
                            <div class="col-6 col-sm-3">
                                <div class="px-2 py-1 rounded border stat-card danger bg-body-tertiary h-100">
                                    <div class="ui-fs-xs text-muted"><?= esc(lang('Dashboard.followupFailedShort')) ?></div>
                                    <div class="h5 mb-0 mt-1 tabular-nums" id="fusFailedMsgsCount">0</div>
                                </div>
                            </div>
                        </div>

                        <div>
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <small class="text-muted fw-semibold"><?= esc(lang('Dashboard.followupNewVisitorsPerWeek')) ?></small>
                                <span class="badge rounded-pill border border-primary text-primary fw-normal tabular-nums" id="fusWeeklyTotal"></span>
                            </div>
                            <div class="ui-h-180px ui-max-h-200px">
                                <canvas id="newVisitorsPerWeekChart"></canvas>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <div class="<?= $triageColClass ?>" id="todaysTriageCard">
            <div class="card h-100 mb-0">
                <div class="card-header py-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <h5 class="mb-0">
                        <i class="bi bi-list-check me-1" aria-hidden="true"></i><?= esc(lang('Dashboard.todaysTriageTitle')) ?>
                    </h5>
                    <?php if ($canModerateRegs && $canViewFollowup): ?>
                        <div class="btn-group btn-group-sm parish-triage-tabs" role="group" aria-label="<?= esc(lang('Dashboard.todaysTriageTitle'), 'attr') ?>">
                            <button type="button" class="btn btn-outline-secondary active" data-triage-tab="all" aria-pressed="true" aria-controls="triageRegistrations triageCalls">
                                <?= esc(lang('Dashboard.triageFilterAll')) ?>
                            </button>
                            <button type="button" class="btn btn-outline-secondary" data-triage-tab="registrations" aria-pressed="false" aria-controls="triageRegistrations triageCalls">
                                <?= esc(lang('Dashboard.triageFilterRegsShort', [$pendingRegCount])) ?>
                            </button>
                            <button type="button" class="btn btn-outline-secondary" data-triage-tab="calls" aria-pressed="false" aria-controls="triageRegistrations triageCalls" id="triageCallsTabBtn">
                                <?= esc(lang('Dashboard.triageFilterCallsShort', [$pendingCallTasksTodayCount])) ?>
                            </button>
                        </div>
                    <?php elseif ($canViewFollowup): ?>
                        <span class="badge rounded-pill border border-primary text-primary fw-normal tabular-nums" id="fusPendingCallsBadge"><?= $pendingCallTasksTodayCount ?></span>
                    <?php else: ?>
                        <span class="badge rounded-pill border border-warning text-warning fw-normal tabular-nums"><?= $pendingRegCount ?></span>
                    <?php endif; ?>
                </div>

                <div class="card-body p-0 d-flex flex-column">
                    <?php if ($canModerateRegs): ?>
                        <div id="triageRegistrations">
                            <div class="px-3 py-1 border-bottom bg-body-tertiary d-flex justify-content-between align-items-center">
                                <span class="ui-fs-xs text-muted text-uppercase fw-semibold"><?= esc(lang('Dashboard.pendingRegistrationsTitle')) ?></span>
                                <span class="badge rounded-pill border border-warning text-warning fw-normal tabular-nums"><?= $pendingRegCount ?></span>
                            </div>
                            <?php if (!empty($pendingRegRows)): ?>
                                <ul class="list-group list-group-flush">
                                    <?php foreach ($pendingRegRows as $reg): ?>
                                        <?php
                                        $regName = trim((string) ($reg['first_name'] ?? '') . ' ' . (string) ($reg['last_name'] ?? ''));
                                        if ($regName === '') {
                                            $regName = (string) ($reg['email'] ?? '-');
                                        }
                                        $regSubmitted = $formatLocalizedDate((string) ($reg['profile_completed_at'] ?? $reg['created_at'] ?? ''), 'MMM d', $locale);
                                        $regRole = trim((string) ($reg['requested_role'] ?? ''));
                                        ?>
                                        <li class="list-group-item py-2 px-3 d-flex justify-content-between align-items-center gap-2">
                                            <div class="min-w-0">
                                                <div class="fw-semibold small text-truncate"><?= esc($regName) ?></div>
                                                <div class="text-muted ui-fs-xs text-truncate tabular-nums">
                                                    <?= esc($regSubmitted) ?><?php if ($regRole !== ''): ?> · <?= esc(ucfirst(str_replace('_', ' ', $regRole))) ?><?php endif; ?>
                                                </div>
                                            </div>
                                            <a href="<?= base_url('people#pendingRegistrationsCard') ?>"
                                                class="btn btn-sm btn-outline-primary rounded-pill py-0 px-2 flex-shrink-0">
                                                <?= esc(lang('Dashboard.reviewItemLabel')) ?>
                                            </a>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else: ?>
                                <div class="p-3">
                                    <div class="personal-empty-state">
                                        <i class="bi bi-person-check" aria-hidden="true"></i>
                                        <div class="small text-muted"><?= esc(lang('Dashboard.noPendingRegistrationsParish')) ?></div>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($canViewFollowup): ?>
                        <div id="triageCalls">
                            <div class="px-3 py-1 border-bottom <?= $canModerateRegs ? 'border-top' : '' ?> bg-body-tertiary d-flex justify-content-between align-items-center">
                                <span class="ui-fs-xs text-muted text-uppercase fw-semibold"><?= esc(lang('Dashboard.callTasksToday')) ?></span>
                                <span class="badge rounded-pill border border-primary text-primary fw-normal tabular-nums" id="triageCallsSectionCount"><?= $pendingCallTasksTodayCount ?></span>
                            </div>
                            <?php if (!empty($pendingCallTasksToday)): ?>
                                <ul class="list-group list-group-flush">
                                    <?php foreach ($pendingCallTasksToday as $task): ?>
                                        <?php
                                        $taskPerson = trim((string) ($task['first_name'] ?? '') . ' ' . (string) ($task['last_name'] ?? ''));
                                        if ($taskPerson === '') {
                                            $taskPerson = '-';
                                        }
                                        $scheduledDate = (string) ($task['scheduled_date'] ?? '');
                                        $isOverdue = $scheduledDate !== '' && $scheduledDate < $todayYmd;
                                        $taskBadgeColor = $isOverdue ? 'danger' : 'warning';
                                        $taskBadgeLabel = $isOverdue ? lang('Dashboard.taskOverdueBadge') : lang('Dashboard.taskDueTodayBadge');
                                        $taskSubtitle = trim((string) ($task['title'] ?? ''));
                                        if ($taskSubtitle === '') {
                                            $taskSubtitle = $formatLocalizedDate($scheduledDate, 'MMM d', $locale);
                                        }
                                        ?>
                                        <li class="list-group-item py-2 px-3 d-flex justify-content-between align-items-center gap-2">
                                            <div class="min-w-0">
                                                <div class="fw-semibold small text-truncate"><?= esc($taskPerson) ?></div>
                                                <div class="text-muted ui-fs-xs text-truncate"><?= esc($taskSubtitle) ?></div>
                                            </div>
                                            <span class="badge rounded-pill border border-<?= $taskBadgeColor ?> text-<?= $taskBadgeColor ?> fw-normal flex-shrink-0">
                                                <?= esc($taskBadgeLabel) ?>
                                            </span>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else: ?>
                                <div class="p-3">
                                    <div class="personal-empty-state">
                                        <i class="bi bi-telephone-check" aria-hidden="true"></i>
                                        <div class="small text-muted"><?= esc(lang('Dashboard.noCallTasksDueToday')) ?></div>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="card-footer py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <?php if ($canModerateRegs): ?>
                        <a href="<?= base_url('people#pendingRegistrationsCard') ?>" class="btn btn-sm btn-outline-primary">
                            <?= esc(lang('Dashboard.reviewRegistrationsBtn')) ?>
                        </a>
                    <?php endif; ?>
                    <?php if ($canViewFollowup): ?>
                        <a href="<?= base_url('followup-workflow/tasks?status=pending&type=call') ?>" class="btn btn-sm btn-outline-secondary">
                            <?= esc(lang('Dashboard.openCallQueueBtn')) ?>
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>
<?php endif; ?>

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script {csp-script-nonce}>
    (function () {
        'use strict';

        const parishLabels = <?= json_encode($sunday_attendance_labels ?? []) ?>;
        const parishAsaValues = <?= json_encode($sunday_attendance_averages ?? []) ?>;
        const parishAscValues = <?= json_encode($communion_attendance_averages ?? []) ?>;
        const parishCtx = document.getElementById('parishAttendanceChart');

        if (parishCtx && parishLabels.length > 0 && typeof Chart !== 'undefined') {
            new Chart(parishCtx, {
                type: 'line',
                data: {
                    labels: parishLabels,
                    datasets: [
                        {
                            label: <?= json_encode(lang('Dashboard.parishPresentCountLegend')) ?>,
                            data: parishAsaValues,
                            borderColor: '#0d6efd',
                            backgroundColor: 'rgba(13, 110, 253, 0.10)',
                            fill: false,
                            tension: 0.25,
                            pointRadius: 3,
                        },
                        {
                            label: <?= json_encode(lang('Dashboard.parishCommunionCountLegend')) ?>,
                            data: parishAscValues,
                            borderColor: '#198754',
                            backgroundColor: 'rgba(25, 135, 84, 0.10)',
                            borderDash: [5, 3],
                            fill: false,
                            tension: 0.25,
                            pointRadius: 3,
                        },
                    ],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        x: {
                            ticks: { color: Chart.defaults.color },
                            grid: { color: Chart.defaults.borderColor },
                        },
                        y: {
                            beginAtZero: true,
                            ticks: { color: Chart.defaults.color },
                            grid: { color: Chart.defaults.borderColor },
                        },
                    },
                    plugins: {
                        legend: {
                            display: true,
                            labels: { color: Chart.defaults.color },
                        },
                    },
                },
            });
        }

        const triageTabs = document.querySelectorAll('[data-triage-tab]');
        const triageRegsSection = document.getElementById('triageRegistrations');
        const triageCallsSection = document.getElementById('triageCalls');

        if (triageTabs.length > 0 && (triageRegsSection || triageCallsSection)) {
            triageTabs.forEach(function (tab) {
                tab.addEventListener('click', function () {
                    const selected = tab.getAttribute('data-triage-tab') || 'all';

                    triageTabs.forEach(function (btn) {
                        const isActive = btn === tab;
                        btn.classList.toggle('active', isActive);
                        btn.setAttribute('aria-pressed', isActive ? 'true' : 'false');
                    });

                    if (triageRegsSection) {
                        triageRegsSection.classList.toggle('d-none', selected === 'calls');
                    }
                    if (triageCallsSection) {
                        triageCallsSection.classList.toggle('d-none', selected === 'registrations');
                    }
                });
            });
        }

        <?php if ($canViewFollowup): ?>
        const statsUrl = <?= json_encode(base_url('dashboard/followup-stats')) ?>;
        const pendingEl = document.getElementById('fusPendingFollowup');
        const kpiPendingEl = document.getElementById('kpiPendingFollowups');
        const callsCountEl = document.getElementById('fusPendingCallsCount');
        const kpiCallsEl = document.getElementById('kpiCallTasksToday');
        const callsSectionCountEl = document.getElementById('triageCallsSectionCount');
        const callsBadgeEl = document.getElementById('fusPendingCallsBadge');
        const callsTabBtnEl = document.getElementById('triageCallsTabBtn');
        const failedBadgeEl = document.getElementById('fusFailedMsgsBadge');
        const failedCountEl = document.getElementById('fusFailedMsgsCount');
        const weeklyTotalEl = document.getElementById('fusWeeklyTotal');
        const spinner = document.getElementById('fuSpinner');
        const visitorCanvas = document.getElementById('newVisitorsPerWeekChart');
        const failedBadgeTemplate = <?= json_encode(lang('Dashboard.followupFailedBadge7d', ['{0}'])) ?>;
        const weeklyTotalTemplate = <?= json_encode(lang('Dashboard.followupWeeklyTotalLabel', ['{0}'])) ?>;
        const callsTabTemplate = <?= json_encode(lang('Dashboard.triageFilterCallsShort', ['{0}'])) ?>;

        let visitorChart = null;

        function buildVisitorChart(labels, data) {
            if (!visitorCanvas || typeof Chart === 'undefined') {
                return;
            }
            const ctx = visitorCanvas.getContext('2d');
            if (visitorChart) {
                visitorChart.data.labels = labels;
                visitorChart.data.datasets[0].data = data;
                visitorChart.update();
                return;
            }
            visitorChart = new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: labels,
                    datasets: [{
                        label: <?= json_encode(lang('Dashboard.followupNewVisitorsDatasetLabel')) ?>,
                        data: data,
                        backgroundColor: 'rgba(13, 110, 253, 0.72)',
                        borderColor: '#0d6efd',
                        borderWidth: 1,
                        borderRadius: 3,
                    }],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        x: {
                            ticks: { color: Chart.defaults.color },
                            grid: { display: false },
                        },
                        y: {
                            beginAtZero: true,
                            ticks: {
                                stepSize: 1,
                                color: Chart.defaults.color,
                            },
                            grid: { color: Chart.defaults.borderColor },
                        },
                    },
                    plugins: {
                        legend: { display: false },
                    },
                },
            });
        }

        function setSpinner(on) {
            if (!spinner) {
                return;
            }
            spinner.classList.toggle('d-none', !on);
        }

        function fetchFollowupStats() {
            setSpinner(true);

            fetch(statsUrl, {
                method: 'GET',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
            })
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error('HTTP ' + response.status);
                    }
                    return response.json();
                })
                .then(function (res) {
                    if (!res.success) {
                        throw new Error(res.message || 'Server error');
                    }

                    if (res.visitors_in_followup !== undefined) {
                        const pendingVal = String(res.visitors_in_followup);
                        if (pendingEl) {
                            pendingEl.textContent = pendingVal;
                        }
                        if (kpiPendingEl) {
                            kpiPendingEl.textContent = pendingVal;
                        }
                    }

                    if (res.call_tasks_today !== undefined) {
                        const callsVal = String(res.call_tasks_today);
                        if (callsCountEl) {
                            callsCountEl.textContent = callsVal;
                        }
                        if (kpiCallsEl) {
                            kpiCallsEl.textContent = callsVal;
                        }
                        if (callsSectionCountEl) {
                            callsSectionCountEl.textContent = callsVal;
                        }
                        if (callsBadgeEl) {
                            callsBadgeEl.textContent = callsVal;
                        }
                        if (callsTabBtnEl) {
                            callsTabBtnEl.textContent = callsTabTemplate.replace('{0}', callsVal);
                        }
                    }

                    const failedCount = Number(res.failed_messages_7d || 0);
                    if (failedCountEl) {
                        failedCountEl.textContent = String(failedCount);
                    }
                    if (failedBadgeEl) {
                        failedBadgeEl.textContent = failedBadgeTemplate.replace('{0}', String(failedCount));
                        failedBadgeEl.classList.toggle('border-danger', failedCount > 0);
                        failedBadgeEl.classList.toggle('text-danger', failedCount > 0);
                        failedBadgeEl.classList.toggle('border-secondary', failedCount === 0);
                        failedBadgeEl.classList.toggle('text-secondary', failedCount === 0);
                    }

                    const weekly = Array.isArray(res.new_visitors_weekly) ? res.new_visitors_weekly : [];
                    const totalVisitors = weekly.reduce(function (sum, row) {
                        return sum + Number(row.count || 0);
                    }, 0);
                    if (weeklyTotalEl) {
                        weeklyTotalEl.textContent = weeklyTotalTemplate.replace('{0}', String(totalVisitors));
                    }

                    buildVisitorChart(
                        weekly.map(function (r) { return r.week; }),
                        weekly.map(function (r) { return r.count; })
                    );
                })
                .catch(function (err) {
                    console.warn('[followupStats] fetch error:', err);
                    if (typeof showAppToast === 'function') {
                        showAppToast(<?= json_encode(lang('Dashboard.followupLoadError')) ?>, 'danger');
                    }
                })
                .finally(function () {
                    setSpinner(false);
                });
        }

        fetchFollowupStats();
        setInterval(fetchFollowupStats, 60000);
        <?php endif; ?>
    }());
</script>
<?= $this->endSection() ?>
