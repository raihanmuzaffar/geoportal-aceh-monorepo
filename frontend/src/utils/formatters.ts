/**
 * Data Formatting & Sanitization Utilities
 * Geoportal Aceh Frontend Architecture
 *
 * Memastikan nilai null ditampilkan berbeda dari angka nol (0),
 * serta pesan error disanitasi dari kebocoran detail internal sistem.
 */

/**
 * Format nilai yang mungkin null atau undefined.
 * Nilai null/undefined menghasilkan '—' (em-dash), BUKAN '0'.
 * Angka 0 tetap ditampilkan sebagai '0'.
 */
export function formatNullableNumber(
  value: number | null | undefined,
  locale = 'id-ID',
  fallback = '—'
): string {
  if (value === null || value === undefined || isNaN(value)) {
    return fallback;
  }
  return value.toLocaleString(locale);
}

export function formatNullableText(
  value: string | null | undefined,
  fallback = '—'
): string {
  if (!value || value.trim() === '') {
    return fallback;
  }
  return value.trim();
}

/**
 * Sanitasi pesan error teknis backend agar aman bagi pengguna akhir
 * dan tidak membocorkan query SQL, stack trace, atau path server.
 */
export function sanitizeErrorMessage(err: unknown, defaultMessage = 'Terjadi kesalahan saat memproses data'): string {
  if (!err) return defaultMessage;

  let message = '';
  let statusCode: number | undefined;
  if (typeof err === 'string') {
    message = err;
  } else if (typeof err === 'object' && err !== null) {
    const maybeAxios = err as {
      response?: {
        status?: number;
        data?: {
          message?: unknown;
          error?: { message?: unknown };
          detail?: { message?: unknown } | string;
        };
      };
      message?: unknown;
    };
    statusCode = maybeAxios.response?.status;
    const responseMessage =
      typeof maybeAxios.response?.data?.message === 'string' && maybeAxios.response.data.message.trim() !== ''
        ? maybeAxios.response.data.message
        : typeof maybeAxios.response?.data?.error?.message === 'string' && maybeAxios.response.data.error.message.trim() !== ''
          ? maybeAxios.response.data.error.message
          : typeof maybeAxios.response?.data?.detail === 'string' && maybeAxios.response.data.detail.trim() !== ''
            ? maybeAxios.response.data.detail
            : typeof maybeAxios.response?.data?.detail === 'object' &&
                maybeAxios.response.data.detail !== null &&
                typeof maybeAxios.response.data.detail.message === 'string'
              ? maybeAxios.response.data.detail.message
              : '';

    if (responseMessage) {
      message = responseMessage;
    } else if (err instanceof Error) {
      message = err.message;
    } else if ('message' in err) {
      message = String(maybeAxios.message);
    }
  }

  // Cek apakah pesan mengandung error teknis database/internal/HTML gateway/secret
  const internalLeakPatterns = [
    /SQLSTATE/i,
    /connection refused/i,
    /syntax error/i,
    /stack trace/i,
    /Traceback \(most recent call last\)/i,
    /PDOException/i,
    /at \/.+\.php/i,
    /File "\/.+\.py"/i,
    /vendor\/laravel/i,
    /<html|<!doctype/i,
    /APP_KEY|DB_PASSWORD|ML_SERVICE_API_KEY/i,
  ];

  for (const pattern of internalLeakPatterns) {
    if (pattern.test(message)) {
      if (statusCode === 413) {
        return 'Ukuran berkas atau data melebihi batas maksimum unggahan yang diizinkan.';
      }
      if (statusCode === 502) {
        return 'Layanan hulu sedang tidak dapat dijangkau sementara (HTTP 502). Silakan coba sesaat lagi.';
      }
      if (statusCode === 503) {
        return 'Layanan sedang tidak tersedia sementara (HTTP 503). Silakan coba sesaat lagi.';
      }
      return 'Layanan server sedang mengalami kendala internal. Silakan coba sesaat lagi.';
    }
  }

  if (/^Request failed with status code \d+$/i.test(message.trim())) {
    if (statusCode === 400) return 'Permintaan tidak valid. Periksa kembali parameter atau format data yang dikirim.';
    if (statusCode === 401) return 'Sesi login tidak valid atau telah berakhir. Silakan masuk kembali.';
    if (statusCode === 403) return 'Anda tidak memiliki izin untuk mengakses sumber daya ini.';
    if (statusCode === 404) return 'Data yang diminta tidak ditemukan.';
    if (statusCode === 409) return 'Permintaan bertentangan dengan status data saat ini.';
    if (statusCode === 410) return 'Target atau endpoint legacy ini telah dihentikan dan tidak lagi didukung (HTTP 410).';
    if (statusCode === 413) return 'Ukuran berkas atau data melebihi batas maksimum unggahan yang diizinkan.';
    if (statusCode === 422) return 'Data yang dikirim tidak memenuhi validasi.';
    if (statusCode === 429) return 'Terlalu banyak permintaan. Silakan coba beberapa saat lagi.';
    if (statusCode === 502) return 'Layanan hulu sedang tidak dapat dijangkau sementara (HTTP 502). Silakan coba sesaat lagi.';
    if (statusCode === 503) return 'Layanan sedang tidak tersedia sementara (HTTP 503). Silakan coba sesaat lagi.';
    if (statusCode && statusCode >= 500) {
      return 'Layanan server sedang mengalami gangguan. Silakan coba sesaat lagi.';
    }
    return defaultMessage;
  }

  return message || defaultMessage;
}

/**
 * Ekstraksi pesan validasi Laravel 422 (Unprocessable Entity)
 */
export function extractLaravelValidationErrors(err: unknown): Record<string, string[]> {
  const errorObj = err as {
    response?: {
      status?: number;
      data?: {
        errors?: Record<string, string[] | string>;
        message?: string;
      };
    };
  };

  if (errorObj?.response?.status === 422 && errorObj.response.data?.errors) {
    const rawErrors = errorObj.response.data.errors;
    const normalized: Record<string, string[]> = {};

    for (const [field, messages] of Object.entries(rawErrors)) {
      normalized[field] = Array.isArray(messages) ? messages : [messages];
    }
    return normalized;
  }

  return {};
}
