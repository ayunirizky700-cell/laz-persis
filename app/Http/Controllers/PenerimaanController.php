<?php
namespace App\Http\Controllers;

use App\Models\Penerimaan;
use App\Models\Muzakki;
use App\Models\Program;
use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PenerimaanController extends Controller
{

    public function index(Request $request)
    {
        $query = Penerimaan::with(['muzakki', 'program']);

        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                // PERBAIKAN: Ubah 'kode_penerimaan' menjadi 'nomor_transaksi'
                $q->where('nomor_transaksi', 'like', '%' . $request->search . '%')
                    ->orWhere('nama_donatur', 'like', '%' . $request->search . '%');
            });
        }
        if ($request->filled('status'))
            $query->where('status', $request->status);
        if ($request->filled('jenis_dana'))
            $query->where('jenis_dana', $request->jenis_dana);

        $penerimaan = $query->latest()->paginate(5);
        $total = Penerimaan::where('status', 'valid')->sum('nominal');

        return view('penerimaan.index', compact('penerimaan', 'total'));
    }

    public function create()
    {
        $muzakki = Muzakki::orderBy('nama')->get();
        $program = Program::where('status', 'aktif')->get();
        return view('penerimaan.create', compact('muzakki', 'program'));
    }

    public function store(Request $request)
    {
        // 1. Validasi Input (Sudah disesuaikan dengan database)
        $validated = $request->validate([
            'tanggal' => 'required|date',
            'muzakki_id' => 'nullable|exists:muzakki,id',
            'nama_donatur' => 'nullable|string|max:255',
            'program_id' => 'nullable|exists:program,id',
            'jenis_dana' => 'required|string',
            'nominal' => 'required|numeric|min:1000',
            'metode_pembayaran' => 'required|string',
            'no_referensi' => 'nullable|string',
            'keterangan' => 'nullable|string',
            'status' => 'required|in:pending,valid',
            // Tambahkan validasi bukti pembayaran
            'bukti_pembayaran' => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
        ]);

        // 2. Otomatis isi created_by
        $validated['created_by'] = auth()->id();

        // 3. Otomatis buat nomor_transaksi (PERBAIKAN UTAMA)
        $tahun = date('Y');
        $lastData = \App\Models\Penerimaan::whereYear('created_at', $tahun)->latest('id')->first();

        // Ambil 4 digit terakhir dari nomor_transaksi lama, jika tidak ada mulai dari 0
        $lastNumber = $lastData ? (int) substr($lastData->nomor_transaksi, -4) : 0;

        // Generate nomor baru (Contoh: TRX-IN-2026-0001)
        $validated['nomor_transaksi'] = 'TRX-IN-' . $tahun . '-' . str_pad($lastNumber + 1, 4, '0', STR_PAD_LEFT);

        // 4. Logika Upload Bukti Pembayaran (Jika ada file yang diupload)
        if ($request->hasFile('bukti_pembayaran')) {
            $path = $request->file('bukti_pembayaran')->store('bukti-penerimaan', 'public');
            $validated['bukti_pembayaran'] = $path;
        }

        // 5. Logika Validasi (Jika statusnya langsung 'valid')
        if ($validated['status'] === 'valid') {
            $validated['validated_by'] = auth()->id();
            $validated['validated_at'] = now();
        }

        // 6. Simpan ke Database
        $penerimaan = \App\Models\Penerimaan::create($validated);

        // 7. Catat Activity Log
        if (class_exists('\App\Models\ActivityLog')) {
            \App\Models\ActivityLog::catat(
                'create',
                'penerimaan',
                'Tambah penerimaan: ' . $penerimaan->nomor_transaksi, // Ubah ke nomor_transaksi
                $penerimaan->id
            );
        }

        // 8. Redirect kembali ke halaman index
        return redirect()->route('penerimaan.index')->with('success', 'Data Penerimaan berhasil disimpan!');
    }

    public function show(Penerimaan $penerimaan)
    {
        $penerimaan->load(['muzakki', 'program', 'validator']);
        return view('penerimaan.show', compact('penerimaan'));
    }

    public function validasi(Request $request, Penerimaan $penerimaan)
    {
        $request->validate(['status' => 'required|in:valid,ditolak']);

        if ($penerimaan->status !== 'pending') {
            return back()->with('error', 'Transaksi ini sudah divalidasi.');
        }

        $penerimaan->update([
            'status' => $request->status,
            'validated_by' => auth()->id(),
            'validated_at' => now(),
        ]);

        ActivityLog::catat(
            'validasi',
            'penerimaan',
            'Validasi: ' . $penerimaan->nomor_transaksi . ' → ' . $request->status, // Ubah ke nomor_transaksi
            $penerimaan->id
        );

        return back()->with('success', 'Status diupdate menjadi ' . $request->status);
    }

    public function edit(Penerimaan $penerimaan)
    {
        $muzakki = \App\Models\Muzakki::orderBy('nama')->get();
        $program = \App\Models\Program::where('status', 'aktif')->orderBy('nama_program')->get();
        return view('penerimaan.edit', compact('penerimaan', 'muzakki', 'program'));
    }

    public function update(Request $request, Penerimaan $penerimaan)
    {
        $validated = $request->validate([
            'tanggal' => 'required|date',
            'muzakki_id' => 'nullable|exists:muzakki,id',
            'nama_donatur' => 'nullable|string|max:100',
            'program_id' => 'nullable|exists:program,id',
            'jenis_dana' => 'required|in:zakat,infaq,sedekah,wakaf,dana_kemanusiaan,csr',
            'nominal' => 'required|numeric|min:1000',
            'metode_pembayaran' => 'required|in:tunai,transfer_bank,qris,e_wallet,lainnya',
            'no_referensi' => 'nullable|string|max:50',
            'keterangan' => 'nullable|string',
            'status' => 'required|in:pending,valid,ditolak,dibatalkan',
            'bukti_pembayaran' => 'nullable|image|mimes:jpeg,png,jpg|max:2048', // Tambahan untuk edit
        ]);

        // Logika Upload Bukti Pembayaran saat Edit
        if ($request->hasFile('bukti_pembayaran')) {
            // Hapus file lama jika ada
            if ($penerimaan->bukti_pembayaran) {
                Storage::disk('public')->delete($penerimaan->bukti_pembayaran);
            }
            $path = $request->file('bukti_pembayaran')->store('bukti-penerimaan', 'public');
            $validated['bukti_pembayaran'] = $path;
        }

        $penerimaan->update($validated);

        \App\Models\ActivityLog::catat('update', 'penerimaan', 'Update: ' . $penerimaan->nomor_transaksi, $penerimaan->id);

        return redirect()->route('penerimaan.index')->with('success', 'Penerimaan diupdate.');
    }

    public function destroy(Penerimaan $penerimaan)
    {
        if ($penerimaan->status === 'valid') {
            return back()->with('error', 'Transaksi valid tidak bisa dihapus.');
        }

        if ($penerimaan->bukti_pembayaran) {
            Storage::disk('public')->delete($penerimaan->bukti_pembayaran);
        }
        $penerimaan->delete();

        return redirect()->route('penerimaan.index')->with('success', 'Data dihapus.');
    }
}