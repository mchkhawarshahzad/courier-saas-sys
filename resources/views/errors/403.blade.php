@extends('errors.minimal')
@section('title', 'You cannot open this page')
@section('message', $exception->getMessage() && $exception->getMessage() !== 'This action is unauthorized.' ? $exception->getMessage() : 'Your role does not include it. Ask an administrator if you need access.')
