@extends('layouts.app')
@section('title', __('engagement.release.title'))
@section('subtitle', __('engagement.release.sub'))
@section('content')
  @include('portal.file._open', ['company' => $company, 'active' => 'release'])
  @php
    $money = fn ($v) => $v === null ? '—' : number_format((float) $v, 2);
    $issued = ! empty($r['issued_at']);
    $hard = array_values(array_filter($e['blockers'], fn ($b) => ! $b['soft'] && $b['step_key'] !== 'release'));
  @endphp
  <div class="panel" data-release-summary>
    <h3>{{ __('engagement.release.summary') }}</h3>
    <div class="row">
      <span class="pill">{{ __('engagement.facts.materiality') }}: {{ $version ? 'v'.$version->version.' — '.$money($version->overall) : '—' }}</span>
      <span class="pill {{ $totals['above_materiality'] ? 'bad' : 'ok' }}">{{ __('engagement.misstatements.uncorrected') }}: {{ $money($totals['uncorrected']) }}</span>
      <span class="pill">{{ __('engagement.completion.going_concern.title') }}: {{ isset($c['going_concern']) ? __("engagement.completion.going_concern.options.{$c['going_concern']}") : '—' }}</span>
      <span class="pill {{ $notes->isEmpty() ? 'ok' : 'bad' }}">{{ __('engagement.notes.open_count', ['count' => $notes->count()]) }}</span>
    </div>
    @if ($hard !== [])
      <p class="msg warn">{{ __('engagement.release.other_blockers', ['count' => count($hard)]) }} <a href="{{ route('clients.file.engagement', [$company, 'year' => $year]) }}">{{ __('engagement.board_link') }}</a></p>
    @endif
    @if ($notes->isNotEmpty())
      <ul data-open-notes>@foreach ($notes as $n)<li>{{ __("engagement.steps.{$n->step_key}") }}: {{ $n->text }}</li>@endforeach</ul>
    @endif
  </div>

  <form class="panel" method="POST" action="{{ route('clients.release.save', $company) }}" data-opinion>@csrf
    <input type="hidden" name="year" value="{{ $year }}">
    <h3>{{ __('engagement.release.opinion') }}</h3>
    @foreach (config('engagement.opinions') as $o)
      <label style="display:block;font-weight:normal"><input type="radio" name="opinion" value="{{ $o }}" @checked(($r['opinion'] ?? null) === $o) @disabled($issued || ! $canManage)> {{ __("engagement.release.opinions.{$o}") }}</label>
    @endforeach
    @php $off = $issued || ! $canManage; @endphp
    <p class="note">{{ __('auditor_report.ui.paragraphs_hint') }}</p>
    @foreach (['basis', 'emphasis', 'other_matter'] as $fld)
      <div class="field" data-report-field="{{ $fld }}"><label>{{ __("engagement.release.{$fld}") }}</label>
        @if (! $off && ! empty($library[$fld]))
          <select class="small" data-insert="{{ $fld }}" style="margin-bottom:4px">
            <option value="">{{ __('auditor_report.ui.insert') }}</option>
            @foreach ($library[$fld] as $key => $item)
              <option value="{{ $key }}" data-for="{{ implode(' ', $item['for'] ?? []) }}" data-text="{{ $item['text'] }}">{{ $item['label'] }}</option>
            @endforeach
          </select>
        @endif
        <textarea name="{{ $fld }}" rows="{{ $fld === 'basis' ? 4 : 2 }}" maxlength="{{ $fld === 'basis' ? 6000 : 3000 }}" @disabled($off)>{{ old($fld, $r[$fld] ?? '') }}</textarea></div>
    @endforeach

    <details @if (! empty($r['gc_text']) || ($c['going_concern'] ?? null) === 'uncertainty_disclosed') open @endif>
      <summary>{{ __('auditor_report.ui.going_concern') }}</summary>
      <p class="note">{{ ($c['going_concern'] ?? null) === 'uncertainty_disclosed' ? __('auditor_report.ui.gc_auto') : __('auditor_report.ui.gc_none') }}</p>
      <div class="field"><label>{{ __('auditor_report.ui.gc_text') }}</label><textarea name="gc_text" rows="2" maxlength="3000" @disabled($off)>{{ old('gc_text', $r['gc_text'] ?? '') }}</textarea></div>
    </details>

    @if ($facts->isLlc())
      <details @if (! empty($r['violations']) || ! empty($r['violations_other'])) open @endif data-violations>
        <summary>{{ __('auditor_report.ui.legal') }}</summary>
        @foreach (config('auditor_report.legal.violations') as $key => $v)
          <label style="display:block;font-weight:normal"><input type="checkbox" name="violations[]" value="{{ $key }}" @checked(in_array($key, old('violations', $ro['violations']), true)) @disabled($off)> {{ $v['label'] }}</label>
        @endforeach
        <div class="field"><label>{{ __('auditor_report.ui.meeting_date') }}</label><input type="text" name="meeting_date" value="{{ old('meeting_date', $ro['meeting_date']) }}" maxlength="40" @disabled($off)></div>
        <div class="field"><label>{{ __('auditor_report.ui.violations_other') }}</label><textarea name="violations_other" rows="2" maxlength="3000" @disabled($off)>{{ old('violations_other', $ro['violations_other']) }}</textarea></div>
      </details>
    @endif

    <details open data-signature>
      <summary>{{ __('auditor_report.ui.signature') }}</summary>
      @php $partners = $company->office?->documentProfile()['partners'] ?? []; @endphp
      <div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
        <label>{{ __('auditor_report.ui.partner') }}
          <select name="partner" @disabled($off)>
            @forelse ($partners as $i => $p)<option value="{{ $i }}" @selected($ro['partner'] === $i)>{{ $p['name'] }} ({{ $p['license'] }})</option>
            @empty<option value="0">—</option>@endforelse
          </select></label>
        <label>{{ __('auditor_report.ui.report_date') }} <input type="date" name="report_date" value="{{ old('report_date', $ro['report_date']) }}" @disabled($off)></label>
        <label>{{ __('auditor_report.ui.report_date_hijri') }} <input type="text" name="report_date_hijri" value="{{ old('report_date_hijri', $ro['report_date_hijri']) }}" placeholder="{{ \App\Support\Hijri::text($ro['report_date'] !== '' ? \Carbon\CarbonImmutable::parse($ro['report_date']) : now()) }}" maxlength="40" @disabled($off)></label>
        <label>{{ __('auditor_report.ui.framework') }}
          <select name="framework" @disabled($off)>@foreach (['smes', 'full'] as $fw)<option value="{{ $fw }}" @selected($ro['framework'] === $fw)>{{ __("auditor_report.ui.frameworks.{$fw}") }}</option>@endforeach</select></label>
        @if ($facts->isLlc())
          <label>{{ __('auditor_report.ui.governance') }}
            <select name="governance" @disabled($off)>@foreach (['auto', 'yes', 'no'] as $g)<option value="{{ $g }}" @selected($ro['governance'] === $g)>{{ __("auditor_report.ui.governance_options.{$g}") }}</option>@endforeach</select></label>
          <label>{{ __('auditor_report.ui.governance_body') }}
            <select name="governance_body" @disabled($off)>@foreach (config('auditor_report.management.governance_bodies') as $gk => $gb)<option value="{{ $gk }}" @selected($ro['governance_body'] === $gk)>{{ $gb }}</option>@endforeach</select></label>
        @endif
      </div>
      @if ($partners === [])<p class="msg warn">{{ __('letters.office_profile_missing') }} @can('users.manage')<a href="{{ route('admin.office-profile') }}">{{ __('nav.items.office_profile.0') }}</a>@endcan</p>@endif
    </details>

    @error('release')<div class="msg bad" data-release-error>{{ $message }}</div>@enderror
    <div class="row" style="gap:8px;margin-top:10px">
      @if ($canManage && ! $issued)<button class="btn" type="submit">{{ __('audit_plan.procedures.save') }}</button>@endif
      @if (! empty($r['opinion']))<a class="btn ghost" href="{{ route('clients.release.report', [$company, 'year' => $year]) }}" data-report-download>⬇ {{ __($issued ? 'auditor_report.ui.download' : 'auditor_report.ui.download_draft') }}</a>@endif
    </div>
  </form>
  <script>
    // A library text goes at the end of its box (to edit: «xxx» marks an amount to type); the basis list shows the opinion's own.
    document.querySelectorAll('[data-insert]').forEach(sel => sel.addEventListener('change', () => {
      const o = sel.selectedOptions[0]; if (!o || !o.value) return;
      const ta = sel.closest('.field').querySelector('textarea');
      ta.value = (ta.value.trim() ? ta.value.trim() + '\n' : '') + o.dataset.text; sel.value = ''; ta.focus();
    }));
    const basisSel = document.querySelector('[data-insert="basis"]');
    const syncBasis = () => { const op = document.querySelector('input[name="opinion"]:checked')?.value;
      basisSel?.querySelectorAll('option[data-for]').forEach(o => o.hidden = !!op && !o.dataset.for.split(' ').includes(op)); };
    document.querySelectorAll('input[name="opinion"]').forEach(i => i.addEventListener('change', syncBasis)); syncBasis();
  </script>

  <div class="panel" data-issue>
    <h3>{{ __('engagement.release.issue_title') }}</h3>
    @if ($issued)
      <p class="msg ok" data-issued>{{ __('engagement.release.issued_line', ['name' => $r['issued_name'] ?? '—', 'at' => \Illuminate\Support\Str::limit($r['issued_at'], 16, ''),
        'version' => $r['snapshot']['materiality_version'] ?? '—']) }}</p>
    @else
      <p class="note">{{ __('engagement.release.issue_hint') }}</p>
      @if ($canManage)
        <form method="POST" action="{{ route('clients.release.issue', $company) }}">@csrf<input type="hidden" name="year" value="{{ $year }}">
          <button class="btn ok" type="submit">{{ __('engagement.release.issue') }}</button></form>
      @endif
    @endif
    @if ($report)<p style="margin-top:8px"><a class="btn ghost small" href="{{ route('clients.file.statements', [$company, 'year' => $year]) }}">{{ __('engagement.release.to_statements') }}</a></p>@endif
  </div>
  @include('portal.file._close')
@endsection
