@extends('errors.page')

@section('title', __('Something went wrong'))
@section('message', __('The panel couldn\'t load this page.'))

@section('operator')
    <section>
        <p>{{ __('If you run this panel, this prints the error on its machine:') }}</p>
        <pre><code>sudo convoy logs web --errors</code></pre>
    </section>
@endsection
