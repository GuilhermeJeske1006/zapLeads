<?php

namespace App\Services\Agency;

use App\Models\AgencyProject;
use App\Models\AgentRun;
use App\Models\ApiUsage;
use App\Models\Lead;
use App\Models\Meeting;
use App\Models\Message;
use App\Models\ToolRun;
use App\Models\WorkflowRun;
use Illuminate\Support\Carbon;

class ProjectMetrics
{
    public function report(AgencyProject $project): array
    {
        $tenant = $project->empresa_id;
        $since = $project->pilot_started_at->max(now()->subDays(30));

        $qualified = Lead::where('empresa_id', $tenant)->where('created_at', '>=', $since)
            ->select(['id', 'telefone_e164', 'enrichment_status', 'contact_confidence', 'ai_insights'])
            ->lazyById(500)->filter(fn (Lead $lead) => $lead->isQualified())->count();
        $meetings = Meeting::where('empresa_id', $tenant)->where('created_at', '>=', $since)
            ->whereIn('status', [Meeting::SCHEDULED, Meeting::DONE, Meeting::NO_SHOW])->count();
        $agents = AgentRun::where('empresa_id', $tenant)->where('created_at', '>=', $since)->where('depth', 0);
        $tools = ToolRun::where('empresa_id', $tenant)->where('created_at', '>=', $since);
        $workflows = WorkflowRun::where('empresa_id', $tenant)->where('created_at', '>=', $since);
        $cost = (float) ApiUsage::where('empresa_id', $tenant)->where('created_at', '>=', $since)->sum('custo_usd');
        $attempts = $agents->count();

        $delivered = Message::query()->from('messages as replies')
            ->join('messages as inbound', function ($join) {
                $join->on('inbound.id', '=', 'replies.reply_to_message_id')
                    ->on('inbound.conversation_id', '=', 'replies.conversation_id');
            })
            ->join('conversations', 'conversations.id', '=', 'replies.conversation_id')
            ->where('conversations.empresa_id', $tenant)->where('replies.created_at', '>=', $since)
            ->where('inbound.sender', 'lead')->whereIn('replies.status', ['delivered', 'read'])
            ->select(['replies.id', 'replies.created_at', 'inbound.created_at as incoming_at']);

        $seconds = 0;
        $replyCount = 0;
        foreach ($delivered->lazyById(500, 'replies.id', 'id') as $message) {
            $seconds += max(0, Carbon::parse($message->incoming_at)->diffInSeconds($message->created_at));
            $replyCount++;
        }

        return [
            'since' => $since,
            'qualified' => $qualified,
            'meetings' => $meetings,
            'successful_workflows' => (clone $workflows)->where('status', WorkflowRun::STATUS_SUCCEEDED)->count(),
            'failed_workflows' => (clone $workflows)->where('status', WorkflowRun::STATUS_FAILED)->count(),
            'failed_tools' => (clone $tools)->whereIn('status', [ToolRun::STATUS_FAILED, ToolRun::STATUS_AMBIGUOUS])->count(),
            'failed_agents' => (clone $agents)->whereIn('status', [AgentRun::FAILED, 'fallback'])->count(),
            'handoff_rate' => $attempts ? 100 * (clone $agents)->where('handoff', true)->count() / $attempts : null,
            'mean_response_seconds' => $replyCount ? $seconds / $replyCount : null,
            'cost' => $cost,
            'cost_per_qualified' => $qualified ? $cost / $qualified : null,
            'cost_per_meeting' => $meetings ? $cost / $meetings : null,
        ];
    }
}
