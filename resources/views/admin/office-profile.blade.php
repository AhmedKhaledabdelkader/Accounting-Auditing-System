@extends('layouts.app')
@section('title', __('office_profile.title'))
@section('subtitle', __('office_profile.sub'))
@push('styles')<link rel="stylesheet" href="/css/portal.css?v={{ @filemtime(public_path('css/portal.css')) }}">@endpush
@section('content')
  @include('partials.flash')
  <form class="panel" method="POST" action="{{ route('admin.office-profile.save') }}" data-office-profile>@csrf @method('PUT')
    <div class="grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px">
      @foreach (['firm_name', 'firm_title', 'license', 'city', 'email', 'phone'] as $f)
        <label>{{ __("office_profile.{$f}") }}
          <input type="{{ $f === 'email' ? 'email' : 'text' }}" name="{{ $f }}" value="{{ old($f, $raw[$f] ?? ($f === 'firm_name' || $f === 'firm_title' ? $profile[$f] : '')) }}" @if ($f === 'email') dir="ltr" @endif></label>
      @endforeach
    </div>
    <label style="display:block;margin-top:12px">{{ __('office_profile.address') }}
      <textarea name="address" rows="2" style="width:100%">{{ old('address', $raw['address'] ?? '') }}</textarea></label>
    <h3 style="margin-top:16px">{{ __('office_profile.partners') }}</h3>
    <table class="tbl">
      <tr><th>{{ __('office_profile.partner_name') }}</th><th>{{ __('office_profile.partner_license') }}</th></tr>
      @foreach (array_pad($profile['partners'], count($profile['partners']) + 2, ['name' => '', 'license' => '']) as $i => $p)
        <tr><td><input type="text" name="partners[{{ $i }}][name]" value="{{ $p['name'] }}" style="width:100%"></td>
          <td><input type="text" name="partners[{{ $i }}][license]" value="{{ $p['license'] }}" style="width:8em"></td></tr>
      @endforeach
    </table>
    <p class="note">{{ __('office_profile.letterhead') }}</p>
    <h3 style="margin-top:16px">{{ __('office_profile.signoff_title') }}</h3>
    <label><input type="hidden" name="single_person_signoff" value="0"><input type="checkbox" name="single_person_signoff" value="1" @checked($raw['single_person_signoff'] ?? false)> {{ __('office_profile.single_person_signoff') }}</label>
    <p class="muted" style="margin:4px 0 12px">{{ __('office_profile.single_person_signoff_hint') }}</p>
    <button class="btn" type="submit">{{ __('office_profile.save') }}</button>
  </form>
@endsection
