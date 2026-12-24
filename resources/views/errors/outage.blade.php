@extends('errors.page')

@section('title', __('The panel isn\'t available'))
@section('message', $message)

@section('operator')
    <section>
        <p>{{ __('If you run this panel, check these on its machine:') }}</p>
        <pre><code>sudo convoy ps
sudo convoy logs {{ $service }}</code></pre>
    </section>
@endsection
