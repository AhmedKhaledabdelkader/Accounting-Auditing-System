@extends('layouts.app')
@section('title', __('auth_pages.forbidden.title'))
@section('subtitle', __('auth_pages.forbidden.sub'))
@section('content')
  <a class="btn" href="/home">{{ __('auth_pages.forbidden.home') }}</a>
@endsection
