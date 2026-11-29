<?php

use App\Http\Controllers\Store\DesignController;
use App\Http\Controllers\Store\DesignerController;
use App\Http\Controllers\Store\DesignerOptionController;
use App\Http\Controllers\Store\DesignImprovementController;
use App\Http\Controllers\Store\EvaluationBatchController;
use App\Http\Controllers\Store\EvaluationController;
use App\Http\Controllers\Store\StudioChatController;
use App\Http\Controllers\Store\StudioController;
use App\Http\Controllers\Store\StudioUploadController;
use Illuminate\Support\Facades\Route;

/*
| Evaluations (module 3) and design studio (module 4) — prefix /store, name store.*
*/

Route::get('evaluations', [EvaluationController::class, 'index'])->name('evaluations.index');
Route::get('evaluations/create', [EvaluationController::class, 'create'])->name('evaluations.create');
Route::post('evaluations', [EvaluationController::class, 'store'])->name('evaluations.store');
Route::get('evaluations/{evaluation}', [EvaluationController::class, 'show'])->name('evaluations.show');
Route::get('evaluations/{evaluation}/compare', [EvaluationController::class, 'compare'])->name('evaluations.compare');
Route::post('evaluations/{evaluation}/decide', [EvaluationController::class, 'decide'])->name('evaluations.decide');
Route::post('evaluations/{evaluation}/retry', [EvaluationController::class, 'retry'])->name('evaluations.retry');
Route::post('evaluations/{evaluation}/improvements', [DesignImprovementController::class, 'store'])->name('improvements.store');
Route::post('improvements/{improvement}/retry', [DesignImprovementController::class, 'retry'])->name('improvements.retry');
Route::post('improvements/{improvement}/regenerate', [DesignImprovementController::class, 'regenerate'])->name('improvements.regenerate');
Route::post('improvements/{improvement}/approve', [DesignImprovementController::class, 'approve'])->name('improvements.approve');
Route::delete('evaluations/{evaluation}', [EvaluationController::class, 'destroy'])->name('evaluations.destroy');

Route::get('batches/create', [EvaluationBatchController::class, 'create'])->name('batches.create');
Route::post('batches', [EvaluationBatchController::class, 'store'])->name('batches.store');
Route::get('batches/{batch}', [EvaluationBatchController::class, 'show'])->name('batches.show');

Route::get('studio', [StudioController::class, 'index'])->name('studio.index');
Route::post('studio', [StudioController::class, 'store'])->name('studio.store');
Route::post('studio/{designRequest}/retry', [StudioController::class, 'retry'])->name('studio.retry');
// The merchant's sketches and fabric photos for a look, uploaded as they are added
Route::post('studio/uploads', [StudioUploadController::class, 'store'])->middleware('throttle:40,1')->name('studio.uploads.store');
Route::delete('studio/uploads/{image}', [StudioUploadController::class, 'destroy'])->whereNumber('image')->name('studio.uploads.destroy');

// The studio as a conversation with the design assistant; each member's chats are their own
Route::get('studio/chat', [StudioChatController::class, 'index'])->name('studio.chat.index');
Route::post('studio/chat/messages', [StudioChatController::class, 'send'])->middleware('throttle:20,1,studio-chat')->name('studio.chat.send');
Route::get('studio/chat/{conversation}', [StudioChatController::class, 'show'])->whereNumber('conversation')->name('studio.chat.show');
Route::post('studio/chat/{conversation}/messages/{message}/confirm', [StudioChatController::class, 'confirm'])->whereNumber(['conversation', 'message'])->middleware('throttle:20,1,studio-chat-confirm')->name('studio.chat.confirm');
Route::post('studio/chat/{conversation}/messages/{message}/retry', [StudioChatController::class, 'retry'])->whereNumber(['conversation', 'message'])->middleware('throttle:20,1,studio-chat')->name('studio.chat.retry');
Route::patch('studio/chat/{conversation}', [StudioChatController::class, 'update'])->whereNumber('conversation')->name('studio.chat.update');
Route::delete('studio/chat/{conversation}', [StudioChatController::class, 'destroy'])->whereNumber('conversation')->name('studio.chat.destroy');

// The AI fashion designer, one of the studio's modes
Route::post('studio/collections', [DesignerController::class, 'store'])->middleware('throttle:10,1')->name('designer.store');
Route::post('studio/collections/{collection}/retry', [DesignerController::class, 'retry'])->name('designer.retry');
Route::post('studio/collections/{collection}/concepts/{index}/redraw', [DesignerController::class, 'redraw'])->whereNumber('index')->middleware('throttle:20,1')->name('designer.redraw');
Route::delete('studio/collections/{collection}', [DesignerController::class, 'destroy'])->name('designer.destroy');
Route::post('studio/designer/advice', [DesignerController::class, 'advise'])->middleware('throttle:6,1')->name('designer.advice');
Route::post('studio/designer/options', [DesignerOptionController::class, 'store'])->middleware('throttle:30,1,designer-options')->name('designer.options.store');
Route::delete('studio/designer/options/{option}', [DesignerOptionController::class, 'destroy'])->whereNumber('option')->name('designer.options.destroy');

Route::get('library', [DesignController::class, 'index'])->name('library.index');
Route::patch('designs/{design}', [DesignController::class, 'update'])->name('designs.update');
Route::post('designs/{design}/refine', [StudioController::class, 'refine'])->name('designs.refine');
Route::get('designs/{design}/download', [DesignController::class, 'download'])->name('designs.download');
Route::delete('designs/{design}', [DesignController::class, 'destroy'])->name('designs.destroy');
