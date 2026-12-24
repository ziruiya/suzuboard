@extends('errors::layout')

@section('title', __('Server Error'))
@section('code', '500')
{{--
    Never render the raw exception message to visitors: it can contain
    SQL fragments, file paths, internal hostnames and reflected user
    input. The generic text below is constant in every environment;
    exception detail belongs in server logs only.
--}}
@section('message', __('Server Error'))
