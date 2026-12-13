-- ============================================================================
-- migration_ai_providers.sql
-- Seed konfigurasi multi-provider cloud AI (failover) ke tabel ai_settings.
-- Urutan prioritas: Groq -> Google Gemini -> NVIDIA NIM -> OpenRouter.
-- Semua dibaca DINAMIS dari UI Pengaturan AI (bukan hard-coded di kode).
-- Database: ai_integrator_test
-- Idempoten: aman dijalankan berkali-kali.
-- ============================================================================

BEGIN;

-- Pastikan tabel ada
CREATE TABLE IF NOT EXISTS ai_settings (
    id SERIAL PRIMARY KEY,
    setting_key VARCHAR(100) UNIQUE NOT NULL,
    setting_value TEXT,
    description TEXT,
    updated_at TIMESTAMP DEFAULT NOW()
);

-- ===== Provider 1: Groq (Primary - tercepat) =====
INSERT INTO ai_settings (setting_key, setting_value, description) VALUES
  ('provider_groq_enabled',   '1', 'Aktifkan provider Groq (prioritas 1 - tercepat)'),
  ('provider_groq_api_url',   'https://api.groq.com/openai/v1/chat/completions', 'Endpoint Groq Chat Completions'),
  ('provider_groq_api_key',   '', 'API key Groq (kosong = provider dilewati otomatis)'),
  ('provider_groq_models',    'openai/gpt-oss-120b,openai/gpt-oss-20b,qwen/qwen3.8-27b', 'Daftar model Groq prioritas (dipisah koma). Diverifikasi via GET /models — llama-3.x & qwen3-32b sudah tidak tersedia (404)')
ON CONFLICT (setting_key) DO NOTHING;

-- ===== Provider 2: Google Gemini (Secondary) =====
INSERT INTO ai_settings (setting_key, setting_value, description) VALUES
  ('provider_gemini_enabled', '1', 'Aktifkan provider Google Gemini (prioritas 2)'),
  ('provider_gemini_api_url', 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions', 'Endpoint Gemini (OpenAI-compatible)'),
  ('provider_gemini_api_key', '', 'API key Google AI Studio (kosong = dilewati otomatis)'),
  ('provider_gemini_models',  'gemini-2.5-flash,gemini-2.5-flash-lite', 'Daftar model Gemini prioritas (dipisah koma)')
ON CONFLICT (setting_key) DO NOTHING;

-- ===== Provider 3: NVIDIA NIM (Tertiary) =====
INSERT INTO ai_settings (setting_key, setting_value, description) VALUES
  ('provider_nvidia_enabled', '1', 'Aktifkan provider NVIDIA NIM (prioritas 3)'),
  ('provider_nvidia_api_url', 'https://integrate.api.nvidia.com/v1/chat/completions', 'Endpoint NVIDIA NIM'),
  ('provider_nvidia_api_key', '', 'API key NVIDIA NIM (kosong = dilewati otomatis)'),
  ('provider_nvidia_models',  'nvidia/nemotron-3.5-bolt-e4b,meta/llama-3.3-70b-instruct,nvidia/nemotron-3.5-super-vl-120b-a12b', 'Daftar model NVIDIA prioritas (dipisah koma). Model cepat didahulukan agar tidak timeout')
ON CONFLICT (setting_key) DO NOTHING;

-- ===== Provider 4: OpenRouter (Quaternary) =====
INSERT INTO ai_settings (setting_key, setting_value, description) VALUES
  ('provider_openrouter_enabled', '1', 'Aktifkan provider OpenRouter (prioritas 4)'),
  ('provider_openrouter_api_url', 'https://openrouter.ai/api/v1/chat/completions', 'Endpoint OpenRouter'),
  ('provider_openrouter_api_key', '', 'API key OpenRouter (kosong = dilewati otomatis)'),
  ('provider_openrouter_models',  'openrouter/free', 'Daftar model OpenRouter prioritas (dipisah koma)')
ON CONFLICT (setting_key) DO NOTHING;

-- ===== Pengaturan umum failover =====
INSERT INTO ai_settings (setting_key, setting_value, description) VALUES
  ('ai_failover_order', 'groq,gemini,nvidia,openrouter', 'Urutan failover provider cloud (dipisah koma)'),
  ('ai_curl_connect_timeout', '8', 'cURL connect timeout (detik) per percobaan'),
  ('ai_curl_timeout', '20', 'cURL total timeout (detik) per percobaan'),
  ('ai_local_fallback_enabled', '1', 'Jika semua cloud gagal, jalankan parser regex lokal (offline)'),
  ('ai_ssl_verify', '1', '1 = verifikasi SSL aktif (produksi). Set 0 hanya di lokal Laragon/Windows jika CA bundle tidak ada')
ON CONFLICT (setting_key) DO NOTHING;

COMMIT;

-- Verifikasi
SELECT setting_key, LEFT(setting_value, 60) AS value, description
FROM ai_settings
WHERE setting_key LIKE 'provider_%' OR setting_key LIKE 'ai_failover%' OR setting_key LIKE 'ai_curl%' OR setting_key LIKE 'ai_local%'
ORDER BY setting_key;