<?php

declare(strict_types=1);

use Gulf\Payments\Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case binding
|--------------------------------------------------------------------------
|
| Bind the package TestCase to both suites so Unit and Feature tests boot the
| Testbench app with the package provider and an in-memory sqlite database.
|
*/

uses(TestCase::class)->in('Unit', 'Feature');
