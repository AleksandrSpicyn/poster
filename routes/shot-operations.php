<?php

declare(strict_types=1);

use App\Http\Controllers\Shots\AbandonController;
use App\Http\Controllers\Shots\ApproveFrameController;
use App\Http\Controllers\Shots\ExportFragmentController;
use App\Http\Controllers\Shots\InspectTakeController;
use App\Http\Controllers\Shots\IssueApprovalController;
use App\Http\Controllers\Shots\LooplingInputController;
use App\Http\Controllers\Shots\PreviewApprovalController;
use App\Http\Controllers\Shots\QualityWorkspaceController;
use App\Http\Controllers\Shots\RecordReviewController;
use App\Http\Controllers\Shots\ResolveController;
use App\Http\Controllers\Shots\RetryDownloadController;
use App\Http\Controllers\Shots\SaveDirectionController;
use App\Http\Controllers\Shots\TakeRequestController;
use App\Http\Middleware\VerifyWorkspaceOwner;
use Illuminate\Support\Facades\Route;

Route::get('generation-objects/{operation}/{binding}', LooplingInputController::class)
    ->whereNumber('operation')->where('binding', '[a-f0-9]{64}')
    ->middleware(['signed', 'throttle:90,1'])->name('loopling.generation-input');

Route::prefix('series/{series}/episodes/{episode}/revisions/{revision}/scenes/{scene}/shots/{shot}')
    ->whereNumber(['series', 'episode', 'revision', 'scene', 'shot', 'prompt'])
    ->middleware(['auth', 'verified', VerifyWorkspaceOwner::class, 'can:manageSeries'])
    ->scopeBindings()
    ->group(function (): void {
        Route::get('quality-workspace', QualityWorkspaceController::class)->name('shots.quality-workspace');
        Route::post('direction', SaveDirectionController::class)->name('shots.direction.save');
        Route::prefix('takes/{prompt}')->group(function (): void {
            Route::prefix('operations/{operation}')->whereNumber('operation')->name('shots.')->group(function (): void {
                Route::post('approve-frame', ApproveFrameController::class)->name('frame.approve');
                Route::get('submit-approval', PreviewApprovalController::class)->name('submit-approval.preview');
                Route::post('submit-approval', IssueApprovalController::class)->name('submit-approval');
                Route::post('resolve', ResolveController::class)->name('resolve');
                Route::post('abandon', AbandonController::class)->name('abandon');
            });
            Route::get('video-request', TakeRequestController::class)->name('shots.takes.request');
            Route::post('inspection', InspectTakeController::class)->middleware('throttle:6,1')->name('shots.inspection');
            Route::post('reviews/{version}/fragments/{interval}', ExportFragmentController::class)
                ->whereNumber('version')->where('interval', '[0-9]+|all')->name('shots.fragments.store');
            Route::post('reviews', RecordReviewController::class)->name('shots.reviews.store');
            Route::post('download-retry', RetryDownloadController::class)->name('shots.download.retry');
        });
    });
