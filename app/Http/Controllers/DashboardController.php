<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Muzakki;
use App\Models\Mustahik;
use App\Models\Penerimaan;
use App\Models\Penyaluran;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index()
    {
        // 1. Data Keuangan
        $totalPenerimaan = Penerimaan::sum('nominal') ?? 0;
        $totalPenyaluran = Penyaluran::sum('nominal') ?? 0;
        $saldo = $totalPenerimaan - $totalPenyaluran;

        // 2. Data Pengguna & Muzakki/Mustahik
        $totalPengguna = User::count();
        $totalSuperAdmin = User::where('role_id', 1)->count();
        $totalAmil = User::where('role_id', 2)->count();
        $totalPimpinan = User::where('role_id', 3)->count();
        
        $totalMuzakki = Muzakki::count(); 
        $totalMustahik = Mustahik::count();

        // 3. Data Grafik Bulanan (Penerimaan & Penyaluran Tahun Ini)
        $tahunIni = date('Y');
        
        // Penerimaan pakai kolom 'tanggal' (karena di tabel penerimaan ada)
        $penerimaanBulanan = Penerimaan::select(
            DB::raw('SUM(nominal) as total'),
            DB::raw('MONTH(tanggal) as bulan')
        )->whereYear('tanggal', $tahunIni)
         ->groupBy('bulan')
         ->pluck('total', 'bulan')->toArray();

        // Penyaluran pakai kolom 'created_at' (karena kolom 'tanggal' tidak ada)
        $penyaluranBulanan = Penyaluran::select(
            DB::raw('SUM(nominal) as total'),
            DB::raw('MONTH(created_at) as bulan')
        )->whereYear('created_at', $tahunIni)
         ->groupBy('bulan')
         ->pluck('total', 'bulan')->toArray();

        // Susun array 12 bulan (Jan - Des)
        $dataPenerimaan = [];
        $dataPenyaluran = [];
        for ($i = 1; $i <= 12; $i++) {
            $dataPenerimaan[] = $penerimaanBulanan[$i] ?? 0;
            $dataPenyaluran[] = $penyaluranBulanan[$i] ?? 0;
        }

        // 4. Ambil Role User yang sedang login
        $role_id = auth()->user()->role_id;

        // 5. Kirim semua data ke View
        return view('dashboard', compact(
            'totalPenerimaan',
            'totalPenyaluran',
            'saldo',
            'totalPengguna',
            'totalSuperAdmin',
            'totalPimpinan',
            'totalAmil',
            'role_id',
            'totalMuzakki',
            'totalMustahik',
            'dataPenerimaan',
            'dataPenyaluran'
        ));
    }
}