<?php

namespace Parish\Controllers;

use App\Controllers\BaseController;
use App\Models\CallTaskModel;
use App\Models\FollowupSequenceModel;
use App\Models\FollowupTemplateModel;
use App\Services\FollowupSequenceService;
use App\Services\VisitorDirectoryService;
use App\Services\VisitorFollowupService;

/**
 * Parish follow-up dashboard — visitor follow-up workflow, task queue,
 * and sequence overview for the follow-up coordinator role.
 */
class FollowupDashboard extends BaseController
{
    public function index()
    {
        if (!auth()->loggedIn()) {
            return redirect()->to('/login');
        }

        $user = auth()->user();
        if ($user === null) {
            return redirect()->to('/login');
        }

        if ($this->isDioceseAdmin() || $this->isProvinceAdmin()) {
            return redirect()->to($this->resolveDashboardScope($user)['route'])
                ->with('error', lang('App.errorUnauthorized'));
        }

        if (!$user->inGroup('followup_coordinator') && ($redirect = $this->requirePermission('followup.manage'))) {
            return $redirect;
        }

        $parishId = $this->getOperationalParishId();
        if (!$parishId) {
            return redirect()->to('/profile')->with('error', lang('App.errorNotFound'));
        }
        $parishId = (int) $parishId;

        $canViewVisitors   = $user->can('visitor.view');
        $canCreateVisitors = $user->can('visitor.create');
        $canViewReports    = $user->can('report.view');
        $canViewFollowup   = $user->can('followup.view');

        $followupQueries  = new VisitorFollowupService();
        $visitorDirectory = new VisitorDirectoryService();
        $sequenceService  = new FollowupSequenceService();
        $callTaskModel    = model(CallTaskModel::class);
        $sequenceModel    = model(FollowupSequenceModel::class);
        $templateModel    = model(FollowupTemplateModel::class);

        $defaultSequenceMissing = !$sequenceService->hasDefaultForParish($parishId);
        $pendingFollowups       = $followupQueries->pendingDistinctPersonsCount($parishId);
        $inProgressCount        = $followupQueries->inProgressVisitorsCount($parishId);
        $dueTodayTasksCount     = $callTaskModel->countDueToday($parishId, 'call');
        $pendingTasksCount      = $callTaskModel->countPending($parishId);

        $now        = new \DateTimeImmutable('now');
        $monthStart = $now->modify('first day of this month')->setTime(0, 0, 0);
        $monthEnd   = $now->modify('last day of this month')->setTime(23, 59, 59);
        $completedRow = db_connect()->table('call_task ct')
            ->select('COUNT(DISTINCT ct.id) AS task_count')
            ->where('ct.parish_id', $parishId)
            ->where('ct.status', 'completed')
            ->where('ct.updated_at >=', $monthStart->format('Y-m-d H:i:s'))
            ->where('ct.updated_at <=', $monthEnd->format('Y-m-d H:i:s'))
            ->get()
            ->getRowArray();
        $completedThisMonth = (int) ($completedRow['task_count'] ?? 0);

        $sequenceCount  = count($sequenceModel->getActiveForParish($parishId));
        $templateCount  = count($templateModel->getAllForParish($parishId));
        $pendingTasks   = array_slice($callTaskModel->getPendingForParish($parishId), 0, 10);
        $recentVisitors = $canViewVisitors ? $visitorDirectory->recentForParish($parishId, 10) : [];

        $recentPersonIds = array_values(array_filter(array_map('intval', array_column($recentVisitors, 'person_id'))));
        $recentProgressMap = $recentPersonIds !== [] ? $followupQueries->progressMapForPersons($recentPersonIds, $parishId) : [];

        $data = array_merge($this->getCommonViewData(lang('Dashboard.parishFollowupDashboard')), [
            'parish_id'                         => $parishId,
            'can_view_visitors'                 => $canViewVisitors,
            'can_create_visitors'               => $canCreateVisitors,
            'can_view_reports'                  => $canViewReports,
            'can_view_followup'                 => $canViewFollowup,
            'default_followup_sequence_missing' => $defaultSequenceMissing,
            'pending_followups'                 => $pendingFollowups,
            'in_progress_count'                 => $inProgressCount,
            'due_today_tasks_count'             => $dueTodayTasksCount,
            'pending_tasks_count'               => $pendingTasksCount,
            'completed_this_month'              => $completedThisMonth,
            'sequence_count'                    => $sequenceCount,
            'template_count'                    => $templateCount,
            'pending_tasks'                     => $pendingTasks,
            'recent_visitors'                   => $recentVisitors,
            'recent_progress_map'               => $recentProgressMap,
        ]);

        return view('Parish\Views\Followup\index', $data);
    }
}
