@extends('layouts.app')
@section('title', 'Account overview')
@section('section', 'Account overview')
@section('content')
<div class="page-heading"><div><p class="eyebrow">CAMPUS ACCOUNT</p><h1>Welcome, {{ auth()->user()->name }}</h1><p class="muted">Your account is active. Contact campus administration if you need help with account details.</p></div></div>
<section class="panel"><p><strong>{{ ucfirst(auth()->user()->role) }}</strong></p><p>{{ auth()->user()->email }}</p><p>{{ auth()->user()->department ?: 'Department not set' }}</p></section>
@endsection
