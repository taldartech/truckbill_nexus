<?php

use App\Support\Workspace\SafeInternalRedirect;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

uses()->group('no-db');

test('relative paths are accepted unchanged', function () {
    expect(SafeInternalRedirect::normalize('/companies', '/dashboard'))
        ->toBe('/companies');

    expect(SafeInternalRedirect::normalize('/parties?q=acme', '/dashboard'))
        ->toBe('/parties?q=acme');
});

test('same-origin absolute urls are normalized to relative paths', function () {
    URL::forceRootUrl('http://localhost');

    $absolute = 'http://localhost/companies';
    expect(SafeInternalRedirect::normalize($absolute, '/dashboard'))
        ->toBe('/companies');
});

test('external and protocol-relative redirects are rejected', function () {
    URL::forceRootUrl('http://localhost');

    expect(fn () => SafeInternalRedirect::normalize('https://evil.example/x', '/'))
        ->toThrow(ValidationException::class);

    expect(fn () => SafeInternalRedirect::normalize('//evil.example/x', '/'))
        ->toThrow(ValidationException::class);
});

test('null redirect uses relative fallback', function () {
    expect(SafeInternalRedirect::normalize(null, '/companies'))
        ->toBe('/companies');
});

test('route helper returns relative paths', function () {
    expect(SafeInternalRedirect::route('owner.companies.index'))->toStartWith('/');
    expect(SafeInternalRedirect::route('owner.companies.index'))->not->toContain('://');
});
