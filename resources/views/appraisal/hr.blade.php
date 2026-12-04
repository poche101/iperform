@extends('layouts.app')
@section('title', 'Staff Performance — Appraisal Review')

@section('nav')
@foreach([['hr.dashboard','ti-chart-bar','HR Overview'],['hr.users','ti-users','Users'],['hr.assignments','ti-arrows-exchange','Assignments'],['hr.cycles','ti-calendar','Cycles'],['hr.tasks','ti-clipboard-list','Task Logs']] as [$route,$icon,$label])
<a href="{{ route($route) }}" class="flex items-center gap-2.5 px-5 py-2.5 text-sm border-l-[3px] {{ request()->routeIs($route) ? 'bg-[#eeedfe] text-[#3C3489] border-[#3C3489] font-medium' : 'text-gray-500 border-transparent hover:bg-[#f5f0ff] hover:text-[#3C3489]' }}">
  <i class="ti {{ $icon }} text-lg w-5"></i> {{ $label }}
</a>
@endforeach
@endsection

@section('content')
@php
  // Broadened from a single exact-status check so this section stays editable
  // across the statuses HR actually sees it in, and only locks once approved.
  $canEdit = $appraisal->status !== 'approved';
@endphp

<div class="bg-white border border-[#e0daf5] rounded-xl p-6 mb-5">
  <div class="flex items-start justify-between gap-6 mb-5">
    <img src="{{ asset('images/lw.png') }}" alt="LoveWorld" class="h-20 w-20 object-contain">
    <div class="text-center flex-1 pt-2">
      <div class="text-lg font-bold text-[#8bc34a] tracking-wide uppercase">Staff Performance Appraisal Form</div>
      <div class="text-lg font-bold text-[#8bc34a] tracking-wide uppercase">{{ $appraisal->cycle->name }}</div>
    </div>
    <div class="flex gap-2 pt-2">
      <a href="{{ route('appraisal.pdf', $appraisal) }}" class="inline-flex items-center gap-2 bg-red-700 text-white px-4 py-2 rounded-lg text-sm font-medium hover:bg-red-800 transition">
        <i class="ti ti-file-download"></i> Export PDF
      </a>
      <a href="{{ route('hr.dashboard') }}" class="inline-flex items-center gap-2 border border-[#e0daf5] text-gray-500 px-4 py-2 rounded-lg text-sm hover:bg-gray-50 transition">
        <i class="ti ti-arrow-left"></i> Back
      </a>
    </div>
  </div>

  <div class="mb-4">
    <div class="font-bold text-gray-800 text-sm mb-1">GUIDELINES – HOW TO USE THIS APPRAISAL FORM</div>
    <div class="text-blue-700 text-sm leading-relaxed">
      Provide full details of personal data in the Vital Information Section.<br>
      Use the 'rating scales' (0–10) to indicate the value of area.<br>
      Give details of achievements, highlighting major areas.
    </div>
  </div>

  <table class="w-full text-sm border border-gray-300">
    <tr class="bg-[#c9d6ea]"><td colspan="4" class="py-1.5 px-3 font-bold text-gray-800 border border-gray-300">VITAL INFORMATION</td></tr>
    <tr>
      <td class="py-2 px-3 font-semibold text-gray-700 border border-gray-300 w-1/5">NAME OF STAFF:</td>
      <td class="py-2 px-3 border border-gray-300 w-3/10">{{ $appraisal->staff->name }}</td>
      <td class="py-2 px-3 font-semibold text-gray-700 border border-gray-300 w-1/5">DEPARTMENT/UNIT:</td>
      <td class="py-2 px-3 border border-gray-300">{{ $appraisal->staff->department }}</td>
    </tr>
    <tr>
      <td class="py-2 px-3 font-semibold text-gray-700 border border-gray-300">NAME OF SUPERVISOR:</td>
      <td class="py-2 px-3 border border-gray-300">{{ $appraisal->supervisor->name ?? '—' }}</td>
      <td class="py-2 px-3 font-semibold text-gray-700 border border-gray-300">RANK:</td>
      <td class="py-2 px-3 border border-gray-300">{{ $appraisal->staff->rank ?? '—' }}</td>
    </tr>
    <tr>
      <td class="py-2 px-3 font-semibold text-gray-700 border border-gray-300">PERIOD APPRAISED:</td>
      <td class="py-2 px-3 border border-gray-300 text-red-600 font-semibold">{{ $appraisal->cycle->name }}</td>
      <td class="py-2 px-3 font-semibold text-gray-700 border border-gray-300">DESIGNATION:</td>
      <td class="py-2 px-3 border border-gray-300">{{ $appraisal->staff->designation }}</td>
    </tr>
    <tr>
      <td class="py-2 px-3 font-semibold text-gray-700 border border-gray-300">DATE SUBMITTED:</td>
      <td class="py-2 px-3 border border-gray-300">{{ $appraisal->submitted_at?->format('d M Y') ?? '—' }}</td>
      <td class="py-2 px-3 border border-gray-300"></td>
      <td class="py-2 px-3 border border-gray-300"></td>
    </tr>
  </table>
</div>

{{-- Read-only sections 1-4 --}}
@foreach([
  ['kras','Section 1: Major Targets & KRA','35%',['#','KRA','Target','Achievement','% Done','Staff','Supervisor']],
  ['tasks','Section 2: Routine & Other Tasks','25%',['#','Task','Performance','% Done','Staff','Supervisor']],
  ['innovations','Section 3: Ideas & Innovations','20%',['#','Idea','Impact','% Done','Staff','Supervisor']],
] as [$rel,$title,$weight,$cols])
<div class="bg-white border border-[#e0daf5] rounded-xl overflow-hidden mb-4">
  <div class="bg-[#eeedfe] px-5 py-3 flex items-center justify-between">
    <div class="font-semibold text-[#3C3489] text-sm">{{ $title }}</div>
    <span class="text-[11px] bg-[#dddafe] text-[#534AB7] px-2 py-0.5 rounded-full">{{ $weight }}</span>
  </div>
  <div class="p-5 overflow-x-auto">
    <table class="w-full text-sm">
      <thead><tr class="bg-[#f5f0ff]">
        @foreach($cols as $col)<th class="text-left py-2 px-3 text-[11px] text-[#534AB7] font-medium">{{ $col }}</th>@endforeach
      </tr></thead>
      <tbody>
        @forelse($appraisal->$rel as $row)
        <tr class="border-t border-[#f0edf8]">
          <td class="py-2 px-3 text-gray-400">{{ $row->sn }}</td>
          @if($rel==='kras')
          <td class="py-2 px-3">{{ $row->kra }}</td><td class="py-2 px-3">{{ $row->target }}</td><td class="py-2 px-3">{{ $row->achievement }}</td>
          @elseif($rel==='tasks')
          <td class="py-2 px-3">{{ $row->task }}</td><td class="py-2 px-3">{{ $row->performance }}</td>
          @else
          <td class="py-2 px-3">{{ $row->idea }}</td><td class="py-2 px-3">{{ $row->impact }}</td>
          @endif
          <td class="py-2 px-3 text-center">
            @php $pct = $row->completion_percentage ?? 0; @endphp
            <div class="flex flex-col items-center gap-1">
              <span class="font-semibold text-xs {{ $pct>=80?'text-green-600':($pct>=50?'text-amber-600':'text-red-500') }}">{{ $pct }}%</span>
              <div class="w-14 bg-gray-200 rounded-full h-1.5">
                <div class="h-1.5 rounded-full {{ $pct>=80?'bg-green-500':($pct>=50?'bg-amber-400':'bg-red-400') }}" style="width:{{ $pct }}%"></div>
              </div>
            </div>
          </td>
          <td class="py-2 px-3 text-center"><span class="bg-[#eeedfe] text-[#3C3489] font-semibold px-2 py-0.5 rounded-full text-xs">{{ $row->staff_score ?? '—' }}</span></td>
          <td class="py-2 px-3 text-center"><span class="bg-green-100 text-green-700 font-semibold px-2 py-0.5 rounded-full text-xs">{{ $row->supervisor_score ?? '—' }}</span></td>
        </tr>
        @empty
        <tr><td colspan="{{ count($cols) }}" class="py-3 px-3 text-gray-400 italic text-sm">None recorded</td></tr>
        @endforelse
      </tbody>
    </table>
  </div>
</div>
@endforeach

{{-- Section 4: Competencies --}}
<div class="bg-white border border-[#e0daf5] rounded-xl overflow-hidden mb-4">
  <div class="bg-[#eeedfe] px-5 py-3 flex items-center justify-between">
    <div class="font-semibold text-[#3C3489] text-sm">Section 4: Core Competencies</div>
    <span class="text-[11px] bg-[#dddafe] text-[#534AB7] px-2 py-0.5 rounded-full">15%</span>
  </div>
  <div class="p-5 overflow-x-auto">
    <table class="w-full text-sm">
      <thead><tr class="bg-[#f5f0ff]"><th class="text-left py-2 px-3 text-[11px] text-[#534AB7] font-medium">#</th><th class="text-left py-2 px-3 text-[11px] text-[#534AB7] font-medium">Competency</th><th class="py-2 px-3 text-[11px] text-[#534AB7] font-medium text-center">Staff</th><th class="py-2 px-3 text-[11px] text-[#534AB7] font-medium text-center">Supervisor</th></tr></thead>
      <tbody>
        @foreach($appraisal->competencies as $c)
        <tr class="border-t border-[#f0edf8]">
          <td class="py-2 px-3 text-gray-400">{{ $c->sn }}</td><td class="py-2 px-3 font-medium text-gray-700">{{ $c->competency }}</td>
          <td class="py-2 px-3 text-center"><span class="bg-[#eeedfe] text-[#3C3489] font-semibold px-2 py-0.5 rounded-full text-xs">{{ $c->staff_score ?? '—' }}</span></td>
          <td class="py-2 px-3 text-center"><span class="bg-green-100 text-green-700 font-semibold px-2 py-0.5 rounded-full text-xs">{{ $c->supervisor_score ?? '—' }}</span></td>
        </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</div>

{{-- Section 7 + Staff Performance Summary share one form so HR's scores save together --}}
<form method="POST" action="{{ route('hr.appraisal.approve', $appraisal) }}" id="hr-form">
@csrf

{{-- Section 7 --}}
<div class="bg-white border border-[#e0daf5] rounded-xl overflow-hidden mb-4">
  <div class="bg-[#eeedfe] px-5 py-3 flex items-center justify-between">
    <div class="font-semibold text-[#3C3489] text-sm">Section 7: Compliance to Administrative Policy</div>
    <span class="text-[11px] bg-[#dddafe] text-[#534AB7] px-2 py-0.5 rounded-full">20%</span>
  </div>
  <div class="p-5 overflow-x-auto">
    @php
      // Hardcoded policy list — must stay in sync with the supervisor grading form
      // (resources/views/appraisal/supervisor.blade.php), since section7_items is now
      // stored keyed by these stable slugs rather than by numeric index.
      $section7Policies = [
        ['key' => 'attendance',    'sn' => 1, 'label' => 'Attendance at work'],
        ['key' => 'chapel',        'sn' => 2, 'label' => 'Chapel Attendance'],
        ['key' => 'punctuality',   'sn' => 3, 'label' => 'Punctuality to work'],
        ['key' => 'reports',       'sn' => 4, 'label' => 'Prompt and consistent submission of weekly and monthly reports'],
        ['key' => 'participation', 'sn' => 5, 'label' => 'Participation in', 'sub' => [
            'Dept./Group Staff Meetings',
            'Dept./Group Prayer Meetings',
            'Blue Elite Book Club Study',
            'All other meetings',
        ]],
      ];
      $section7Saved = is_array($appraisal->section7_items) ? $appraisal->section7_items : (json_decode($appraisal->getRawOriginal('section7_items'), true) ?? []);
      $misconduct = is_array($appraisal->section7_misconduct) ? $appraisal->section7_misconduct : (json_decode($appraisal->getRawOriginal('section7_misconduct'), true) ?? ['score' => 0, 'comment' => '']);

      $sec7ComplianceSum = 0;
      foreach ($section7Policies as $policy) {
        $sec7ComplianceSum += $section7Saved[$policy['key']]['score'] ?? 0;
      }
      $sec7ComplianceSum += $misconduct['score'] ?? 0;
      $sec7ComplianceMax = (count($section7Policies) + 1) * 10;

      $sec7SummarySum = ($appraisal->overall_contribution_score ?? 0)
        + ($appraisal->key_strengths_score ?? 0)
        + ($appraisal->areas_for_improvement_score ?? 0);
      $sec7SummaryMax = 30;
    @endphp
    <table class="w-full text-sm">
      <thead><tr class="bg-[#f5f0ff]"><th class="py-2 px-3 text-[11px] text-[#534AB7] font-medium">#</th><th class="text-left py-2 px-3 text-[11px] text-[#534AB7] font-medium">Policy</th><th class="py-2 px-3 text-[11px] text-[#534AB7] font-medium text-center">Score</th><th class="text-left py-2 px-3 text-[11px] text-[#534AB7] font-medium">Comments</th></tr></thead>
      <tbody>
        @foreach($section7Policies as $policy)
        @php $saved = $section7Saved[$policy['key']] ?? []; @endphp
        <tr class="border-t border-[#f0edf8]">
          <td class="py-2 px-3 text-gray-400">{{ $policy['sn'] }}</td>
          <td class="py-2 px-3 text-gray-700">
            {{ $policy['label'] }}
            @if(!empty($policy['sub']))
              <ul class="mt-1 pl-4 list-disc text-gray-600 text-[13px]">
                @foreach($policy['sub'] as $subItem)
                <li>{{ $subItem }}</li>
                @endforeach
              </ul>
            @endif
          </td>
          <td class="py-2 px-3 text-center">
            @if($canEdit)
            <input type="number" min="0" max="10" step="1" name="section7[{{ $policy['key'] }}][score]" value="{{ $saved['score'] ?? '' }}" data-sec7-score class="w-16 text-center border border-[#e0daf5] rounded-lg px-2 py-1 text-sm focus:outline-none focus:border-[#7F77DD]">
            @else
            <span class="bg-green-100 text-green-700 font-semibold px-2 py-0.5 rounded-full text-xs">{{ $saved['score'] ?? '—' }}</span>
            @endif
          </td>
          <td class="py-2 px-3 text-gray-500 text-xs">
            @if($canEdit)
            <textarea name="section7[{{ $policy['key'] }}][comment]" rows="2" class="w-full border border-[#e0daf5] rounded-lg px-2 py-1 text-xs focus:outline-none focus:border-[#7F77DD]" placeholder="Comment">{{ $saved['comment'] ?? '' }}</textarea>
            @else
            {{ $saved['comment'] ?? '—' }}
            @endif
          </td>
        </tr>
        @endforeach

        <tr class="bg-[#dce6f5]">
          <td colspan="4" class="py-1.5 px-3 font-semibold text-[#3C3489] text-xs">Indicate records of misconduct in the month</td>
        </tr>
        <tr class="border-t border-[#f0edf8]">
          <td class="py-2 px-3 text-gray-400">6</td>
          <td class="py-2 px-3 text-gray-700">Number of official warnings and other disciplinary actions for negligence or misconduct</td>
          <td class="py-2 px-3 text-center">
            @if($canEdit)
            <input type="number" min="0" max="10" step="1" name="section7_misconduct[score]" value="{{ $misconduct['score'] ?? '' }}" data-sec7-score class="w-16 text-center border border-[#e0daf5] rounded-lg px-2 py-1 text-sm focus:outline-none focus:border-[#7F77DD]">
            @else
            <span class="bg-green-100 text-green-700 font-semibold px-2 py-0.5 rounded-full text-xs">{{ $misconduct['score'] ?? '—' }}</span>
            @endif
          </td>
          <td class="py-2 px-3 text-gray-500 text-xs">
            @if($canEdit)
            <textarea name="section7_misconduct[comment]" rows="2" class="w-full border border-[#e0daf5] rounded-lg px-2 py-1 text-xs focus:outline-none focus:border-[#7F77DD]" placeholder="Comment">{{ $misconduct['comment'] ?? '' }}</textarea>
            @else
            {{ $misconduct['comment'] ?? '—' }}
            @endif
          </td>
        </tr>

        <tr class="bg-[#f5f0ff] font-semibold text-[#3C3489]">
          <td colspan="2" class="py-2 px-3">Policy / Compliance Total</td>
          <td class="py-2 px-3 text-center"><span id="sec7-compliance-total">{{ $sec7ComplianceSum }}</span> / {{ $sec7ComplianceMax }}</td>
          <td></td>
        </tr>
      </tbody>
    </table>
    <div class="grid grid-cols-3 gap-4 mt-4 text-sm">
      <div>
        <div class="text-xs text-gray-400 mb-1">Overall Contribution <span class="text-[#3C3489] font-semibold">({{ $appraisal->overall_contribution_score ?? '—' }}/10)</span></div>
        <div class="text-gray-700">{{ $appraisal->overall_contribution ?: '—' }}</div>
      </div>
      <div>
        <div class="text-xs text-gray-400 mb-1">Key Strengths <span class="text-[#3C3489] font-semibold">({{ $appraisal->key_strengths_score ?? '—' }}/10)</span></div>
        <div class="text-gray-700">{{ $appraisal->key_strengths ?: '—' }}</div>
      </div>
      <div>
        <div class="text-xs text-gray-400 mb-1">Areas for Improvement <span class="text-[#3C3489] font-semibold">({{ $appraisal->areas_for_improvement_score ?? '—' }}/10)</span></div>
        <div class="text-gray-700">{{ $appraisal->areas_for_improvement ?: '—' }}</div>
      </div>
    </div>
    <div class="mt-3 flex items-center justify-between bg-[#f5f0ff] border border-[#e0daf5] rounded-lg px-4 py-2.5 text-sm">
      <span class="font-medium text-[#3C3489]">Performance Summary Total</span>
      <span class="font-semibold text-[#3C3489]">{{ $sec7SummarySum }} / {{ $sec7SummaryMax }}</span>
    </div>
    <div class="mt-2 flex items-center justify-between bg-[#3C3489] rounded-lg px-4 py-2.5 text-sm">
      <span class="font-medium text-white">Section 7 Grand Total</span>
      <span class="font-semibold text-white"><span id="sec7-grand-total">{{ $sec7ComplianceSum + $sec7SummarySum }}</span> / {{ $sec7ComplianceMax + $sec7SummaryMax }}</span>
    </div>
    @if($canEdit)
    <div class="mt-3">
      <label class="block text-xs text-gray-400 mb-1">Section 7 total score comment</label>
      <textarea name="total_score_comment" rows="2" class="w-full border border-[#e0daf5] rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-[#7F77DD]" placeholder="Comment on the Section 7 total (optional)">{{ $appraisal->total_score_comment }}</textarea>
    </div>
    @elseif($appraisal->total_score_comment)
    <div class="mt-3 text-xs text-gray-500"><span class="text-gray-400">Total score comment:</span> {{ $appraisal->total_score_comment }}</div>
    @endif
  </div>
</div>

{{-- Supervisor confirmation --}}
<div class="bg-white border border-[#e0daf5] rounded-xl p-5 mb-4 text-sm">
  <div class="font-semibold text-gray-800 mb-1">Work Confirmation</div>
  <div class="text-gray-500 mb-2">Supervisor confirmed staff was actively engaged and eligible for payment.</div>
  <div><span class="text-gray-400">Salary to be paid:</span> <strong>{{ $appraisal->salary_percent ?? '—' }}%</strong></div>
  @if($appraisal->supervisor_comments)
  <div class="mt-2"><span class="text-gray-400">Supervisor comments:</span> {{ $appraisal->supervisor_comments }}</div>
  @endif
</div>

{{-- Staff Performance Summary Section --}}
<div class="bg-white border-2 border-[#534AB7] rounded-xl overflow-hidden mb-4">
  <div class="bg-[#3C3489] px-5 py-3">
    <div class="font-semibold text-white text-sm">Staff Performance Summary — Performance Management Only</div>
    <div class="text-xs text-white/60">SUPERVISORS ARE NOT TO GO BEYOND THIS POINT</div>
  </div>
  <div class="p-5">
    <div class="bg-amber-50 border border-amber-200 rounded-lg px-4 py-2.5 text-xs text-amber-700 mb-4">
      <strong>Formula:</strong> S1=(avg sup score/10)×35 · S2=(avg/10)×25 · S3=(avg/10)×20 · S4=(Sec7total/60)×20 · Overall=S1+S2+S3+S4 − (queries × {{ \App\Models\Appraisal::QUERY_PENALTY }})
    </div>
    @php
      $queryCount = $appraisal->queryCount();
      $queryPenalty = \App\Models\Appraisal::QUERY_PENALTY;
    @endphp
    <div class="flex flex-wrap items-center justify-between gap-3 bg-red-50 border border-red-200 rounded-lg px-4 py-3 mb-4">
      <div>
        <div class="text-sm font-medium text-red-700">Queries issued to this staff</div>
        <div class="text-xs text-red-500">Each query deducts {{ $queryPenalty }} marks from the overall score.</div>
      </div>
      <div class="flex items-center gap-3">
        @if($canEdit)
        <input type="number" min="0" max="50" step="1" name="queries_count" id="queries_count" value="{{ $queryCount }}" class="w-20 text-center border border-red-200 rounded-lg px-2 py-1.5 text-sm focus:outline-none focus:border-red-400">
        @else
        <span class="font-semibold text-red-700">{{ $queryCount }}</span>
        @endif
        <div class="text-sm text-red-700 font-semibold">− <span id="query-deduction">{{ $queryCount * $queryPenalty }}</span> marks</div>
      </div>
    </div>
    <div class="mb-4">
      <button type="button" id="auto-calc-btn" onclick="autoCalculate()" class="inline-flex items-center gap-2 bg-[#534AB7] text-white px-4 py-2 rounded-lg text-sm font-medium hover:bg-[#3C3489] transition">
        <i class="ti ti-calculator"></i> Auto-calculate totals
      </button>
    </div>
    <div class="grid grid-cols-2 gap-4 mb-4">
      @foreach([['staff_performance_s1_weighted','Section 1 — KRA (35 marks)'],['staff_performance_s2_weighted','Section 2 — Routines (25 marks)'],['staff_performance_s3_weighted','Section 3 — Innovations (20 marks)'],['staff_performance_s4_weighted','Section 4 — Compliance (20 marks)']] as [$field,$label])
      <div>
        <label class="block text-xs text-gray-400 mb-1">{{ $label }}</label>
        @if($canEdit)
        <input type="number" step="0.01" name="{{ $field }}" id="{{ $field }}" value="{{ $appraisal->$field }}" class="w-full border border-[#e0daf5] rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-[#7F77DD]">
        @else
        <div class="text-lg font-bold text-[#3C3489]">{{ $appraisal->$field ?? '—' }}</div>
        @endif
      </div>
      @endforeach
    </div>
    <div class="border-t border-[#e0daf5] pt-4 mb-4 flex items-center justify-between">
      <div>
        <div class="text-xs text-gray-400">Overall Performance Score</div>
        <div class="text-4xl font-bold text-[#3C3489]" id="overall-display">{{ $appraisal->staff_performance_overall ?? '—' }}</div>
        <input type="hidden" name="staff_performance_overall" id="staff_performance_overall" value="{{ $appraisal->staff_performance_overall }}">
      </div>
      <div class="text-right">
        <div class="text-xs text-gray-400">Appraisal Grade</div>
        <div class="text-5xl font-bold text-[#3C3489]" id="grade-display">{{ $appraisal->staff_performance_grade ?? '—' }}</div>
        <input type="hidden" name="staff_performance_grade" id="staff_performance_grade" value="{{ $appraisal->staff_performance_grade }}">
      </div>
    </div>
    <div>
      <div class="flex items-center justify-between mb-2">
        <label class="text-xs text-gray-500 font-medium">Performance Management / Staff Performance Comments</label>
        <button type="button" onclick="aiComment()" class="inline-flex items-center gap-1.5 bg-[#534AB7] text-white px-3 py-1.5 rounded-lg text-xs font-medium hover:bg-[#3C3489] transition">
          <i class="ti ti-sparkles"></i> AI Assist
        </button>
      </div>
      @if($canEdit)
      <textarea name="staff_performance_comments" id="staff_performance_comments" rows="4" class="w-full border border-[#e0daf5] rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-[#7F77DD]" placeholder="Enter staff performance comments or use AI Assist...">{{ $appraisal->staff_performance_comments }}</textarea>
      @else
      <div class="text-sm text-gray-700 leading-relaxed">{{ $appraisal->staff_performance_comments ?: '—' }}</div>
      @endif
    </div>
  </div>
</div>

@if($canEdit)
<div class="flex gap-3">
  <a href="{{ route('hr.dashboard') }}" class="inline-flex items-center gap-2 border border-[#e0daf5] text-gray-500 px-5 py-2.5 rounded-lg text-sm hover:bg-gray-50 transition">Cancel</a>
  <button type="submit" class="inline-flex items-center gap-2 bg-[#3C3489] text-white px-5 py-2.5 rounded-lg text-sm font-medium hover:bg-[#26215C] transition">
    <i class="ti ti-check"></i> Approve appraisal
  </button>
</div>
@endif
</form>

{{-- Send back to the staff member to fix (before the appraisal is approved) --}}
@if(in_array($appraisal->status, ['submitted', 'with_staff_performance'], true))
<div class="bg-white border border-amber-200 rounded-xl p-5 mt-5" x-data="{ open: false }">
  <div class="flex items-center justify-between gap-3 flex-wrap">
    <div>
      <div class="font-semibold text-gray-800 text-sm">Not properly filled?</div>
      <div class="text-xs text-gray-500">Send it back to {{ $appraisal->staff->name }} to correct. They can edit and submit again.</div>
    </div>
    <button type="button" @click="open = !open" class="inline-flex items-center gap-2 border border-amber-400 text-amber-700 px-4 py-2 rounded-lg text-sm font-medium hover:bg-amber-50 transition">
      <i class="ti ti-arrow-back-up"></i> Send back to staff
    </button>
  </div>
  <form method="POST" action="{{ route('hr.appraisal.return', $appraisal) }}" x-show="open" x-cloak style="display:none" class="mt-4"
        onsubmit="return confirm('Send this appraisal back to the staff member?')">
    @csrf
    <label class="block text-xs font-medium text-gray-500 mb-1">What does the staff member need to fix? (required)</label>
    <textarea name="return_reason" rows="3" required minlength="5" maxlength="1000"
              class="w-full border border-[#e0daf5] rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-[#7F77DD]"
              placeholder="e.g. Section 2 tasks are missing details. Please add them and resubmit.">{{ old('return_reason') }}</textarea>
    @error('return_reason')<div class="text-xs text-red-500 mt-1">{{ $message }}</div>@enderror
    <div class="mt-3">
      <button type="submit" class="inline-flex items-center gap-2 bg-amber-600 text-white px-4 py-2 rounded-lg text-sm font-medium hover:bg-amber-700 transition">
        <i class="ti ti-send"></i> Send back
      </button>
    </div>
  </form>
</div>
@endif
@endsection

@section('scripts')
<script>
async function autoCalculate() {
  const btn = document.getElementById('auto-calc-btn');
  btn.innerHTML = '<span class="animate-spin inline-block">⟳</span> Calculating...';
  btn.disabled = true;
  // Send the Section 7 scores currently on screen so they are saved before the totals are worked out
  const res = await fetch('{{ route("hr.appraisal.calculate", $appraisal) }}', {
    method:'POST', headers:{'X-CSRF-TOKEN':window.csrfToken,'Accept':'application/json'},
    body: new FormData(document.getElementById('hr-form'))
  });
  if (!res.ok) {
    alert('Could not calculate. Check that every Section 7 score is between 0 and 10.');
    btn.innerHTML = '<i class="ti ti-calculator"></i> Auto-calculate totals';
    btn.disabled = false;
    return;
  }
  const d = await res.json();
  ['s1','s2','s3','s4'].forEach((k,i) => {
    const el = document.getElementById(['staff_performance_s1_weighted','staff_performance_s2_weighted','staff_performance_s3_weighted','staff_performance_s4_weighted'][i]);
    if(el) el.value = d[k] ?? '';
  });
  const qd = document.getElementById('query-deduction');
  if (qd && d.deduction !== undefined) qd.textContent = d.deduction;
  document.getElementById('overall-display').textContent = d.overall ?? '—';
  document.getElementById('staff_performance_overall').value = d.overall ?? '';
  document.getElementById('grade-display').textContent = d.grade ?? '—';
  document.getElementById('staff_performance_grade').value = d.grade ?? '';
  btn.innerHTML = '<i class="ti ti-calculator"></i> Auto-calculate totals';
  btn.disabled = false;
}

// Live Section 7 totals while HR types
(function () {
  const summary = {{ (int) $sec7SummarySum }};
  const inputs = document.querySelectorAll('[data-sec7-score]');
  const compliance = document.getElementById('sec7-compliance-total');
  const grand = document.getElementById('sec7-grand-total');
  function update() {
    let sum = 0;
    inputs.forEach(i => { sum += Math.min(10, Math.max(0, parseFloat(i.value) || 0)); });
    if (compliance) compliance.textContent = sum;
    if (grand) grand.textContent = sum + summary;
  }
  inputs.forEach(i => i.addEventListener('input', update));
})();

// Live query deduction label
(function () {
  const q = document.getElementById('queries_count');
  const out = document.getElementById('query-deduction');
  if (q && out) q.addEventListener('input', () => { out.textContent = Math.max(0, parseInt(q.value, 10) || 0) * {{ \App\Models\Appraisal::QUERY_PENALTY }}; });
})();

async function aiComment() {
  const btn = event.target.closest('button');
  btn.innerHTML = '<span class="animate-spin inline-block">⟳</span> Generating...';
  btn.disabled = true;
  const res = await fetch('{{ route("hr.appraisal.ai-comment", $appraisal) }}', {
    method:'POST', headers:{'X-CSRF-TOKEN':window.csrfToken,'Accept':'application/json','Content-Type':'application/json'}
  });
  const d = await res.json();
  document.getElementById('staff_performance_comments').value = d.comment;
  btn.innerHTML = '<i class="ti ti-sparkles"></i> AI Assist';
  btn.disabled = false;
}
</script>
@endsection
