<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Facility;
use App\Models\Ingredient;
use App\Models\Product;
use App\Services\OpenRouterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AiController extends Controller
{
    public function __construct(private OpenRouterService $ai) {}

    public function extractCertificate(Request $request): JsonResponse
    {
        $request->validate([
            'image' => 'required|file|mimes:jpg,jpeg,png|max:10240',
        ]);

        try {
            $file    = $request->file('image');
            $base64  = base64_encode(file_get_contents($file->getRealPath()));
            $mime    = $file->getMimeType() ?? 'image/jpeg';
            $dataUrl = "data:{$mime};base64,{$base64}";

            $messages = [[
                'role'    => 'user',
                'content' => [
                    [
                        'type'      => 'image_url',
                        'image_url' => ['url' => $dataUrl],
                    ],
                    [
                        'type' => 'text',
                        'text' => <<<'PROMPT'
You are an expert in reading Indonesian halal certificates issued by MUI, BPJPH, or foreign halal certifying bodies (e.g. JAKIM, MUIS).

Extract the following fields from this certificate image and return ONLY a valid JSON object with no explanation or markdown:

{
  "sh_number": "the certificate number (Nomor SH / Nomor Sertifikat Halal)",
  "issuing_body": "one of exactly: MUI, LPH, or FOREIGN_HCB",
  "issuing_body_name": "full name of the certifying body, e.g. LPPOM MUI",
  "issue_date": "YYYY-MM-DD format or null if not found",
  "expiry_date": "YYYY-MM-DD format or null if not found",
  "brand_name": "the brand or product name on the certificate or null"
}

If a field cannot be clearly read, use null. Return only the JSON object, nothing else.
PROMPT
                    ],
                ],
            ]];

            $result = $this->ai->chatCompletion($messages, 'anthropic/claude-haiku-4-5', 512);
            $parsed = $this->ai->extractJson($result['content']);

            $validBodies = ['MUI', 'LPH', 'FOREIGN_HCB'];

            return response()->json([
                'sh_number'         => isset($parsed['sh_number']) ? (string) $parsed['sh_number'] : null,
                'issuing_body'      => in_array($parsed['issuing_body'] ?? '', $validBodies) ? $parsed['issuing_body'] : null,
                'issuing_body_name' => isset($parsed['issuing_body_name']) ? (string) $parsed['issuing_body_name'] : null,
                'issue_date'        => isset($parsed['issue_date']) ? (string) $parsed['issue_date'] : null,
                'expiry_date'       => isset($parsed['expiry_date']) ? (string) $parsed['expiry_date'] : null,
                'brand_name'        => isset($parsed['brand_name']) ? (string) $parsed['brand_name'] : null,
            ]);
        } catch (\Exception $e) {
            Log::warning('AI certificate extraction failed', ['error' => $e->getMessage()]);
            return response()->json(['error' => 'Layanan AI tidak tersedia. Silakan isi manual.'], 503);
        }
    }

    public function classifyIngredient(Request $request): JsonResponse
    {
        $request->validate([
            'name' => 'required|string|min:2|max:255',
        ]);

        $name = trim($request->input('name'));

        try {
            $prompt = <<<PROMPT
You are an expert in halal food compliance under Indonesian BPJPH regulations (UU 33/2014 and PP 42/2024).

Classify the halal risk level of this food ingredient: "{$name}"

Risk level definitions:
- no_risk: Naturally halal with no contamination risk. Examples: water, fresh vegetables, rice, sugar, salt, eggs, fresh fruit, plain salt, honey.
- low_risk: Generally halal but minor processing concerns may exist. Certificate recommended but not mandatory. Examples: wheat flour, plain vegetable oil, cocoa powder, vinegar, baking soda.
- medium_risk: Processed or compound ingredients where manufacturing process or additives may involve non-halal elements. Certificate required. Examples: MSG, food colorings, artificial preservatives, emulsifiers of plant origin, soy sauce, oyster sauce, margarine, compound chocolate.
- high_risk: Animal-derived or may contain animal derivatives. Certificate is mandatory. Examples: gelatin, lard, enzymes, rennet, carmine (E120), shellac (E904), any ingredient labeled E471 (mono- and diglycerides), L-cysteine (E920), bone char.

Return ONLY a valid JSON object, nothing else:
{"risk_level": "no_risk"|"low_risk"|"medium_risk"|"high_risk", "reason": "One sentence in Indonesian or English explaining why."}
PROMPT;

            $result = $this->ai->chatCompletion(
                [['role' => 'user', 'content' => $prompt]],
                'anthropic/claude-haiku-4-5',
                200
            );

            $parsed     = $this->ai->extractJson($result['content']);
            $validLevels = ['no_risk', 'low_risk', 'medium_risk', 'high_risk'];
            $riskLevel  = in_array($parsed['risk_level'] ?? '', $validLevels) ? $parsed['risk_level'] : 'medium_risk';
            $reason     = substr(strip_tags((string) ($parsed['reason'] ?? '')), 0, 300);

            return response()->json([
                'risk_level' => $riskLevel,
                'reason'     => $reason,
            ]);
        } catch (\Exception $e) {
            Log::warning('AI ingredient classification failed', ['error' => $e->getMessage(), 'name' => $name]);
            return response()->json(['error' => 'Layanan AI tidak tersedia.'], 503);
        }
    }

    public function generateSjphSection(Request $request): JsonResponse
    {
        $aiSections = [
            'kebijakan_halal',
            'prosedur_aktivitas_kritis',
            'kemampuan_telusur',
            'penanganan_produk_tidak_halal',
            'audit_internal',
            'kaji_ulang_manajemen',
        ];

        $request->validate([
            'section'     => 'required|string|in:' . implode(',', $aiSections),
            'facility_id' => 'required|integer|exists:facilities,id',
        ]);

        $companyId = $request->user()->activeCompanyId();
        $facility  = Facility::findOrFail($request->input('facility_id'));
        abort_if($facility->company_id !== $companyId, 403);

        try {
            $company    = Company::findOrFail($companyId);
            $products   = Product::where('company_id', $companyId)->active()->count();
            $ingredients = Ingredient::where('company_id', $companyId)->count();

            $categoryMap = [
                'bahan_baku'     => 'bahan baku',
                'bahan_tambahan' => 'bahan tambahan',
                'bahan_penolong' => 'bahan penolong',
            ];
            $ingredientCategories = Ingredient::where('company_id', $companyId)
                ->select('category')
                ->distinct()
                ->pluck('category')
                ->map(fn ($c) => $categoryMap[$c] ?? $c)
                ->implode(', ');

            $section      = $request->input('section');
            $companyName  = $company->name;
            $facilityName = $facility->name;

            $sectionInstructions = [
                'kebijakan_halal' => "Tulis pernyataan Kebijakan Halal resmi untuk dokumen SJPH perusahaan ini. Sertakan: komitmen perusahaan terhadap produksi halal, kepatuhan terhadap UU No. 33/2014 tentang Jaminan Produk Halal dan PP No. 42/2024, ruang lingkup yang berlaku untuk semua karyawan dan pemasok, serta komitmen perbaikan berkelanjutan. Gunakan bahasa formal BPJPH. Panjang: 250-400 kata.",

                'prosedur_aktivitas_kritis' => "Tulis Prosedur Aktivitas Kritis (SOP) untuk dokumen SJPH. Bagi menjadi 4 subseksi dengan penomoran: (7.1) Penerimaan Bahan — prosedur menerima bahan baku dari pemasok, termasuk verifikasi dokumen halal; (7.2) Penyimpanan — prosedur penyimpanan terpisah antara bahan halal dan tidak halal; (7.3) Produksi — prosedur produksi untuk mencegah kontaminasi silang; (7.4) Pengemasan — prosedur pengemasan dan pelabelan halal. Setiap subseksi berisi 4-5 langkah bernomor. Panjang: 350-500 kata.",

                'kemampuan_telusur' => "Tulis bagian Kemampuan Telusur (Traceability) untuk dokumen SJPH. Cakup: sistem penomoran batch/lot untuk setiap bahan dan produk, rantai keterlacakan dari bahan baku hingga distribusi, target waktu pelacakan (maksimal 2 jam untuk investigasi internal), periode penyimpanan dokumen minimum (2 tahun), dan prosedur recall jika ditemukan ketidaksesuaian. Gunakan bahasa formal dan sebutkan nama perusahaan dan fasilitas. Panjang: 250-400 kata.",

                'penanganan_produk_tidak_halal' => "Tulis prosedur Penanganan Produk yang Tidak Memenuhi Kriteria Halal untuk dokumen SJPH. Cakup: identifikasi dan karantina produk yang diduga tidak memenuhi kriteria halal, investigasi penyebab, tindakan koreksi (pemusnahan atau pembersihan), analisis akar masalah, prosedur recall jika produk sudah didistribusikan, dan pelaporan kepada manajemen. Gunakan bahasa formal. Panjang: 250-400 kata.",

                'audit_internal' => "Tulis bagian Audit Internal Halal untuk dokumen SJPH. Cakup: frekuensi minimum (1 kali per 6 bulan), ruang lingkup audit (semua aspek SJPH termasuk bahan, produksi, penyimpanan, dokumentasi), kualifikasi tim auditor (internal terlatih atau pihak ketiga kompeten), format dokumentasi (temuan, tindakan korektif, tenggat waktu), proses tindak lanjut dan verifikasi, serta pelaporan hasil audit kepada Manajemen Puncak. Panjang: 250-400 kata.",

                'kaji_ulang_manajemen' => "Tulis bagian Kaji Ulang Manajemen untuk dokumen SJPH. Cakup: frekuensi minimum (1 kali per tahun), agenda yang harus dibahas (evaluasi kinerja SJPH periode sebelumnya, hasil audit internal, status tindakan korektif, kebutuhan sumber daya SDM dan infrastruktur, target perbaikan untuk periode berikutnya, perubahan regulasi atau persyaratan halal), format dokumentasi notulen rapat, dan distribusi hasil kaji ulang kepada pihak terkait. Panjang: 250-400 kata.",
            ];

            $instruction = $sectionInstructions[$section];

            $prompt = <<<PROMPT
Kamu adalah ahli kepatuhan halal Indonesia dan dokumentasi SJPH/BPJPH.

Nama Perusahaan: {$companyName}
Nama Fasilitas: {$facilityName}
Jumlah produk aktif: {$products}
Jumlah bahan: {$ingredients}
Kategori bahan yang digunakan: {$ingredientCategories}

{$instruction}

Persyaratan penulisan:
- Gunakan Bahasa Indonesia formal
- Sebutkan nama perusahaan dan fasilitas secara natural di tempat yang relevan
- Referensikan UU No. 33/2014 dan/atau PP No. 42/2024 jika sesuai
- Format dengan heading jelas dan daftar bernomor/poin sesuai kebutuhan
- Kembalikan teks biasa saja (tanpa markdown, tanpa JSON, tanpa penjelasan tambahan)
PROMPT;

            $result = $this->ai->chatCompletion(
                [['role' => 'user', 'content' => $prompt]],
                'anthropic/claude-sonnet-4-6',
                1500
            );

            return response()->json([
                'section' => $section,
                'text'    => trim($result['content']),
            ]);
        } catch (\Exception $e) {
            Log::warning('AI SJPH section generation failed', ['error' => $e->getMessage(), 'section' => $request->input('section')]);
            return response()->json(['error' => 'Layanan AI tidak tersedia. Silakan coba lagi.'], 503);
        }
    }
}
