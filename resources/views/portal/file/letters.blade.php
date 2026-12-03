@extends('layouts.app')
@section('title', __('letters.title'))
@section('subtitle', $company->name_ar.' — '.$year)
@section('content')
  @include('portal.file._open', ['company' => $company, 'active' => 'letters'])
  <div class="panel" data-letters>
    <p class="note">{{ __('letters.intro') }}</p>
    @if ($profileMissing)
      <p class="msg warn">{{ __('letters.office_profile_missing') }} @can('users.manage')<a href="{{ route('admin.office-profile') }}">{{ __('nav.items.office_profile.0') }}</a>@endcan</p>
    @endif
    <form method="GET" class="row" action="{{ url()->current() }}" style="gap:12px;align-items:end">
      @if (request('client'))<input type="hidden" name="client" value="{{ request('client') }}">@endif
      <label>{{ __('letters.year') }} <input type="number" name="year" value="{{ $year }}" min="2000" max="2100" style="width:7em"></label>
      <label>{{ __('letters.date') }} <input type="date" name="date" value="{{ $date->format('Y-m-d') }}"></label>
      <button class="btn ghost small" type="submit">↻</button>
      <a class="btn" href="{{ route('clients.letters.zip', [$company, 'year' => $year, 'date' => $date->format('Y-m-d')]) }}" data-letters-zip>{{ __('letters.download_all') }}</a>
    </form>
  </div>

  @foreach (config('letters.groups') as $group)
    @continue(! isset($letters[$group]))
    <div class="panel">
      <h3>{{ __("letters.groups.{$group}") }}</h3>
      <table class="tbl">
        <tbody>
        @foreach ($letters[$group] as $l)
          <tr @class(['muted' => ! $l['applies']]) data-letter="{{ $l['key'] }}">
            <td>{{ $l['title'] }}</td>
            <td>
              @if (! $l['applies'])<span class="pill">{{ __('letters.not_applicable') }}</span>@endif
              @if ($l['per'] !== null)
                <span class="pill {{ $l['parties'] ? 'ok' : '' }}">{{ $l['parties'] ? __('letters.parties', ['count' => $l['parties']]) : __('letters.no_parties') }}</span>
              @endif
              @if ($l['request'])<span class="pill">{{ __('letters.with_request') }}</span>@endif
            </td>
            <td style="text-align:end"><a class="btn ghost small" href="{{ route('clients.letters.download', [$company, $l['key'], 'year' => $year, 'date' => $date->format('Y-m-d')]) }}">{{ __('letters.download') }}</a></td>
          </tr>
        @endforeach
        </tbody>
      </table>
    </div>
  @endforeach
  @include('portal.file._close')
@endsection
