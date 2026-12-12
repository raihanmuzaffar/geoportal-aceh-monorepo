import { useCallback, useEffect, useId, useState } from 'react';
import { AlertCircle, RefreshCw, RotateCcw } from 'lucide-react';
import {
  applyParentRegionChange,
  regionService,
  type DistrictOption,
  type ProvinceOption,
  type RegencyOption,
  type RegionFilterSelection,
  type VillageOption,
} from '../../services/regionService';
import { sanitizeErrorMessage } from '../../utils/formatters';

interface CascadingRegionFilterProps {
  value: RegionFilterSelection;
  onChange: (next: RegionFilterSelection) => void;
  variant?: 'editorial' | 'dashboard' | 'compact';
  showVillage?: boolean;
  disabled?: boolean;
  onRegencyLabelChange?: (label: string) => void;
  onDistrictLabelChange?: (label: string) => void;
}

export default function CascadingRegionFilter({
  value,
  onChange,
  variant = 'editorial',
  showVillage = true,
  disabled = false,
  onRegencyLabelChange,
  onDistrictLabelChange,
}: CascadingRegionFilterProps) {
  const baseId = useId();
  const [provinces, setProvinces] = useState<ProvinceOption[]>([]);
  const [regencies, setRegencies] = useState<RegencyOption[]>([]);
  const [districts, setDistricts] = useState<DistrictOption[]>([]);
  const [villages, setVillages] = useState<VillageOption[]>([]);

  const [loadingLevel, setLoadingLevel] = useState<'province' | 'regency' | 'district' | 'village' | null>(null);
  const [errorMsg, setErrorMsg] = useState<string | null>(null);
  const [reloadNonce, setReloadNonce] = useState(0);

  const retryLoad = useCallback(() => {
    setErrorMsg(null);
    setReloadNonce((n) => n + 1);
  }, []);

  // Load provinces once (or on retry)
  useEffect(() => {
    const controller = new AbortController();
    setLoadingLevel('province');
    setErrorMsg(null);
    regionService
      .getProvinces(undefined, controller.signal)
      .then((list) => {
        if (!controller.signal.aborted) {
          setProvinces(list);
        }
      })
      .catch((err: unknown) => {
        if (!controller.signal.aborted) {
          setErrorMsg(sanitizeErrorMessage(err, 'Gagal memuat daftar provinsi.'));
        }
      })
      .finally(() => {
        if (!controller.signal.aborted) {
          setLoadingLevel((curr) => (curr === 'province' ? null : curr));
        }
      });

    return () => controller.abort();
  }, [reloadNonce]);

  // Load regencies whenever province changes
  useEffect(() => {
    const controller = new AbortController();
    setLoadingLevel('regency');
    regionService
      .getRegencies(value.province_code, undefined, controller.signal)
      .then((list) => {
        if (!controller.signal.aborted) {
          setRegencies(list);
        }
      })
      .catch((err: unknown) => {
        if (!controller.signal.aborted) {
          setErrorMsg(sanitizeErrorMessage(err, 'Gagal memuat daftar kabupaten/kota.'));
        }
      })
      .finally(() => {
        if (!controller.signal.aborted) {
          setLoadingLevel((curr) => (curr === 'regency' ? null : curr));
        }
      });

    return () => controller.abort();
  }, [value.province_code, reloadNonce]);

  // Load districts whenever regency changes
  useEffect(() => {
    if (!value.regency_code) {
      setDistricts([]);
      return;
    }

    const controller = new AbortController();
    setLoadingLevel('district');
    regionService
      .getDistricts(value.regency_code, undefined, controller.signal)
      .then((list) => {
        if (!controller.signal.aborted) {
          setDistricts(list);
        }
      })
      .catch((err: unknown) => {
        if (!controller.signal.aborted) {
          setErrorMsg(sanitizeErrorMessage(err, 'Gagal memuat daftar kecamatan.'));
        }
      })
      .finally(() => {
        if (!controller.signal.aborted) {
          setLoadingLevel((curr) => (curr === 'district' ? null : curr));
        }
      });

    return () => controller.abort();
  }, [value.regency_code, reloadNonce]);

  // Load villages whenever district changes
  useEffect(() => {
    if (!showVillage || !value.district_code) {
      setVillages([]);
      return;
    }

    const controller = new AbortController();
    setLoadingLevel('village');
    regionService
      .getVillages(value.district_code, undefined, controller.signal)
      .then((list) => {
        if (!controller.signal.aborted) {
          setVillages(list);
        }
      })
      .catch((err: unknown) => {
        if (!controller.signal.aborted) {
          setErrorMsg(sanitizeErrorMessage(err, 'Gagal memuat daftar desa/kelurahan.'));
        }
      })
      .finally(() => {
        if (!controller.signal.aborted) {
          setLoadingLevel((curr) => (curr === 'village' ? null : curr));
        }
      });

    return () => controller.abort();
  }, [showVillage, value.district_code, reloadNonce]);

  const hasAnySelection = Boolean(
    value.province_code || value.regency_code || value.district_code || value.village_code,
  );

  const labelClass =
    variant === 'editorial'
      ? 'block text-xs font-semibold text-ink-2'
      : 'block text-xs font-medium text-neutral-700';

  const selectClass =
    variant === 'editorial'
      ? 'mt-1 min-h-11 w-full rounded border border-line-strong bg-surface px-3 text-sm text-ink focus:border-forest focus:outline-none focus:ring-2 focus:ring-forest/30 disabled:cursor-not-allowed disabled:bg-surface-soft disabled:text-ink-3'
      : 'mt-1 min-h-[44px] w-full rounded-lg border border-[#d6d3cb] bg-white px-3 text-sm text-[#141414] focus:border-[#141414] focus:outline-none focus:ring-2 focus:ring-[#141414]/20 disabled:cursor-not-allowed disabled:bg-[#f4f3f0] disabled:text-neutral-500';

  const gridClass =
    variant === 'compact'
      ? 'grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4'
      : showVillage
        ? 'grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4'
        : 'grid grid-cols-1 gap-3 sm:grid-cols-3';

  return (
    <div className="space-y-2" aria-label="Filter bertingkat wilayah administratif">
      <div className={gridClass}>
        <div>
          <label htmlFor={`${baseId}-province`} className={labelClass}>
            Provinsi
          </label>
          <select
            id={`${baseId}-province`}
            value={value.province_code ?? ''}
            disabled={disabled || loadingLevel === 'province'}
            onChange={(e) => {
              onChange(applyParentRegionChange(value, 'province', e.target.value));
              onRegencyLabelChange?.('');
              onDistrictLabelChange?.('');
            }}
            className={selectClass}
          >
            <option value="">
              {loadingLevel === 'province'
                ? 'Memuat provinsi...'
                : provinces.length === 0
                  ? 'Data provinsi belum tersedia'
                  : 'Semua provinsi'}
            </option>
            {provinces.map((p) => (
              <option key={p.id} value={p.kode_provinsi}>
                {p.kode_provinsi} · {p.nama_provinsi}
              </option>
            ))}
          </select>
        </div>

        <div>
          <label htmlFor={`${baseId}-regency`} className={labelClass}>
            Kabupaten / Kota
          </label>
          <select
            id={`${baseId}-regency`}
            value={value.regency_code ?? ''}
            disabled={disabled || loadingLevel === 'regency'}
            onChange={(e) => {
              const code = e.target.value;
              const match = regencies.find((r) => r.kode_kabupaten_kota === code);
              onChange(applyParentRegionChange(value, 'regency', code, match?.id ?? null));
              onRegencyLabelChange?.(match?.nama_kabupaten_kota ?? '');
              onDistrictLabelChange?.('');
            }}
            className={selectClass}
          >
            <option value="">
              {loadingLevel === 'regency'
                ? 'Memuat kabupaten/kota...'
                : regencies.length === 0
                  ? 'Data kabupaten/kota belum tersedia'
                  : 'Semua kabupaten/kota'}
            </option>
            {regencies.map((r) => (
              <option key={r.id} value={r.kode_kabupaten_kota}>
                {r.kode_kabupaten_kota} · {r.nama_kabupaten_kota}
              </option>
            ))}
          </select>
        </div>

        <div>
          <label htmlFor={`${baseId}-district`} className={labelClass}>
            Kecamatan
          </label>
          <select
            id={`${baseId}-district`}
            value={value.district_code ?? ''}
            disabled={disabled || !value.regency_code || loadingLevel === 'district'}
            onChange={(e) => {
              const code = e.target.value;
              const match = districts.find((d) => d.kode_kecamatan === code);
              onChange(applyParentRegionChange(value, 'district', code, match?.id ?? null));
              onDistrictLabelChange?.(match?.nama_kecamatan ?? '');
            }}
            className={selectClass}
          >
            <option value="">
              {!value.regency_code
                ? 'Pilih kabupaten/kota dulu'
                : loadingLevel === 'district'
                  ? 'Memuat kecamatan...'
                  : districts.length === 0
                    ? 'Data kecamatan belum tersedia'
                    : 'Semua kecamatan'}
            </option>
            {districts.map((d) => (
              <option key={d.id} value={d.kode_kecamatan}>
                {d.kode_kecamatan} · {d.nama_kecamatan}
              </option>
            ))}
          </select>
        </div>

        {showVillage ? (
          <div>
            <label htmlFor={`${baseId}-village`} className={labelClass}>
              Desa / Kelurahan
            </label>
            <select
              id={`${baseId}-village`}
              value={value.village_code ?? ''}
              disabled={disabled || !value.district_code || loadingLevel === 'village'}
              onChange={(e) => {
                const code = e.target.value;
                const match = villages.find((v) => v.kode_kelurahan_desa === code);
                onChange(applyParentRegionChange(value, 'village', code, match?.id ?? null));
              }}
              className={selectClass}
            >
              <option value="">
                {!value.district_code
                  ? 'Pilih kecamatan dulu'
                  : loadingLevel === 'village'
                    ? 'Memuat desa/kelurahan...'
                    : villages.length === 0
                      ? 'Data desa/kelurahan belum tersedia'
                      : 'Semua desa/kelurahan'}
              </option>
              {villages.map((v) => (
                <option key={v.id} value={v.kode_kelurahan_desa}>
                  {v.kode_kelurahan_desa} · {v.nama_kelurahan_desa}
                </option>
              ))}
            </select>
          </div>
        ) : null}
      </div>

      <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
        {loadingLevel ? (
          <span role="status" className="text-neutral-600">
            Memuat data wilayah...
          </span>
        ) : (
          <span className="text-neutral-600">
            {value.regency_code && districts.length === 0 && !errorMsg
              ? 'Referensi kecamatan belum terimpor untuk kabupaten/kota ini.'
              : value.district_code && villages.length === 0 && showVillage && !errorMsg
                ? 'Referensi desa/kelurahan belum terimpor untuk kecamatan ini.'
                : 'Hierarki 4 tingkat mengikuti kode resmi BPS/Kemendagri.'}
          </span>
        )}

        {hasAnySelection ? (
          <button
            type="button"
            disabled={disabled}
            onClick={() => {
              onChange({});
              onRegencyLabelChange?.('');
              onDistrictLabelChange?.('');
            }}
            className="inline-flex min-h-[44px] items-center gap-1.5 rounded border border-[#d6d3cb] bg-white px-3 text-xs font-medium text-[#141414] hover:bg-[#f4f3f0]"
          >
            <RotateCcw className="h-3.5 w-3.5" aria-hidden="true" />
            Atur ulang wilayah
          </button>
        ) : null}
      </div>

      {errorMsg ? (
        <div
          role="alert"
          className="flex flex-wrap items-center justify-between gap-3 rounded border border-red-300 bg-red-50 px-3 py-2 text-xs text-red-800"
        >
          <span className="flex items-center gap-2">
            <AlertCircle className="h-4 w-4 shrink-0" aria-hidden="true" />
            {errorMsg}
          </span>
          <button
            type="button"
            onClick={retryLoad}
            className="inline-flex min-h-[44px] items-center gap-1.5 rounded border border-red-300 bg-white px-3 text-xs font-semibold text-red-800 hover:bg-red-100"
          >
            <RefreshCw className="h-3.5 w-3.5" aria-hidden="true" />
            Muat ulang wilayah
          </button>
        </div>
      ) : null}
    </div>
  );
}
