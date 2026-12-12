<?php

use App\Http\Controllers\ControlSheetPdfController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Public\QrVerificationPublicController;
use App\Http\Controllers\ReceiptAttachmentController;
use App\Http\Controllers\SppdAssignmentController;
use App\Http\Controllers\SppdPhotoController;
use App\Http\Controllers\Web\ReceiptWebController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return redirect()->route('dashboard');
});

// Rute Verifikasi Publik (Scan QR Code Fisik - Bebas Login)
Route::get('/verify/{qr_token}', [QrVerificationPublicController::class, 'show'])
    ->middleware('throttle:30,1')
    ->name('public.verify');

// Rute Internal Terproteksi Autentikasi & RBAC
Route::middleware('auth')->group(function () {
    Route::get('/dashboard', function () {
        return Inertia::render('Dashboard');
    })->name('dashboard');

    // Routes Kuitansi
    Route::get('/receipts', [ReceiptWebController::class, 'index'])
        ->middleware('permission:kuitansi.view')
        ->name('receipts.index');

    Route::get('/receipts/create', function () {
        return Inertia::render('Receipts/Create');
    })->middleware('permission:kuitansi.create')->name('receipts.create');

    Route::get('/receipts/{id}/edit', [ReceiptWebController::class, 'edit'])
        ->middleware('permission:kuitansi.edit')
        ->name('receipts.edit');

    // Routes Verifikasi & Workspace
    Route::get('/verification', function () {
        return Inertia::render('Verification/Index');
    })->middleware('permission:verification.queue')->name('verification.index');

    Route::get('/verification/{id}/workspace', [ReceiptWebController::class, 'verificationWorkspace'])
        ->middleware('permission:verification.audit')
        ->name('verification.workspace');

    // Routes Lembar Kendali & Lampiran
    Route::get('/control-sheet/{id}', [ReceiptWebController::class, 'controlSheet'])
        ->middleware('permission:kuitansi.view')
        ->name('control-sheet.show');

    Route::get('/control-sheet/{id}/download-pdf', [ControlSheetPdfController::class, 'download'])
        ->middleware('permission:kuitansi.view')
        ->name('control-sheet.download-pdf');

    Route::get('/receipts/{kuitansiId}/attachments/{attachmentId}/preview', [ReceiptAttachmentController::class, 'preview'])
        ->where('attachmentId', '[0-9]{1,18}')
        ->middleware('permission:kuitansi.view')
        ->name('receipts.attachments.preview');

    Route::get('/sppd/photo/{kuitansiId}/{pesertaId?}', [SppdPhotoController::class, 'preview'])
        ->where('pesertaId', '[0-9]{1,18}')
        ->middleware('permission:kuitansi.view')
        ->name('sppd.photo.preview');

    Route::get('/sppd-report', function () {
        return Inertia::render('Sppd/Index');
    })->middleware('permission:kuitansi.view')->name('sppd.report.index');

    Route::get('/sppd-assignments', [SppdAssignmentController::class, 'index'])
        ->middleware('permission:kuitansi.view')
        ->name('sppd-assignments.index');
    Route::get('/sppd-assignments/create', [SppdAssignmentController::class, 'create'])
        ->middleware('permission:kuitansi.create|kuitansi.edit')
        ->name('sppd-assignments.create');
    Route::get('/sppd-assignments/{id}', [SppdAssignmentController::class, 'show'])
        ->where('id', '[0-9]{1,18}')
        ->middleware('permission:kuitansi.view')
        ->name('sppd-assignments.show');
    Route::get('/sppd-assignments/{id}/edit', [SppdAssignmentController::class, 'edit'])
        ->where('id', '[0-9]{1,18}')
        ->middleware('permission:kuitansi.edit')
        ->name('sppd-assignments.edit');
    Route::get('/sppd-assignments/{id}/pdf', [SppdAssignmentController::class, 'pdf'])
        ->where('id', '[0-9]{1,18}')
        ->middleware('permission:kuitansi.view')
        ->name('sppd-assignments.pdf');

    // Routes Bundles / SPP
    Route::get('/bundles', function () {
        return Inertia::render('Bundles/Index');
    })->middleware('permission:bundle.view')->name('bundles.index');

    // Routes Master Pegawai (BP, BPP, & Kasubag / VERIFIKATOR)
    Route::get('/pegawai', function (Request $request) {
        $user = $request->user();
        abort_if(! $user || (! $user->isSkpdWide() && $user->unit_kerja_id === null), 403, 'Akun Anda belum terhubung dengan unit kerja.');

        return Inertia::render('Pegawai/Index');
    })->middleware('permission:pegawai.manage|user.manage')->name('pegawai.index');

    // Routes Manajemen Pengguna & Penugasan PPTK (Kecamatan Administrator / Kepegawaian)
    Route::get('/users', function (Request $request) {
        $user = $request->user();
        abort_if(! $user || $user->isKelurahanScoped() || ! $user->isSkpdWide() || $user->unitKerja?->tipe === 'KELURAHAN', 403, 'Hanya administrator tingkat SKPD yang dapat mengakses halaman ini.');

        return Inertia::render('Users/Index');
    })->middleware('permission:user.manage')->name('users.index');

    // Routes Manajemen Kode Rekening & Alokasi Pagu (SKPD & Kelurahan untuk unit kerjanya)
    Route::get('/budget-management', function (Request $request) {
        $user = $request->user();
        abort_if(! $user || (! $user->isSkpdWide() && $user->unit_kerja_id === null), 403, 'Akun Anda belum terhubung dengan unit kerja.');

        return Inertia::render('Budget/Manage');
    })->middleware('permission:budget.manage')->name('budget-management.index');

    // Routes Master Rekap Belanja Operasi (Khusus VERIFIKATOR & SEKMAT Kecamatan)
    Route::get('/master-rekap-belanja-operasi', function () {
        return Inertia::render('MasterRekapBelanjaOperasi/Index');
    })->middleware('permission:rekap_belanja_operasi.manage')->name('master-rekap-belanja-operasi.index');

    // Routes Pengaturan Kepatuhan, Tarif Pajak, & Master SBM (Khusus VERIFIKATOR & SEKMAT Kecamatan)
    Route::get('/compliance-settings', function () {
        return Inertia::render('Compliance/Index');
    })->middleware('permission:rekap_belanja_operasi.manage')->name('compliance-settings.index');

    // Routes Laporan & Filterisasi Rekap Belanja Operasi
    Route::get('/rekap-belanja-operasi', function () {
        return Inertia::render('RekapBelanjaOperasi/Index');
    })->middleware('permission:kuitansi.view')->name('rekap-belanja-operasi.index');

    // Profile Routes
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
});

require __DIR__.'/auth.php';
