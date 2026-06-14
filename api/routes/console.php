<?php

use Illuminate\Support\Facades\Artisan;

Artisan::command('about:payments', function (): void {
    $this->info('SEOS Payments Service');
});
