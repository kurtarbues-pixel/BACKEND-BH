import { api } from '../api/client';

export interface LocationOption {
  code: string;
  name: string;
  type?: string;
  isNcrGroup?: boolean;
  isIndependentGroup?: boolean;
}

type ApiLocation = { code: string | number; name: string; type?: string; isNcrGroup?: boolean; isIndependentGroup?: boolean };

async function getLocations(path: string): Promise<LocationOption[]> {
  const payload = await api<unknown>(path);
  if (!Array.isArray(payload)) throw new Error('The location directory returned an unexpected response.');
  const locations = payload.filter((item): item is ApiLocation =>
    !!item && typeof item === 'object' && 'code' in item && 'name' in item
  ).map((item) => ({
    code: String(item.code),
    name: String(item.name),
    ...(typeof item.type === 'string' ? { type: item.type } : {}),
    ...(item.isNcrGroup ? { isNcrGroup: true } : {}),
    ...(item.isIndependentGroup ? { isIndependentGroup: true } : {}),
  }));
  if (locations.length === 0) throw new Error('The Philippine location directory returned no options. Please retry.');
  return locations;
}

let provincePromise: Promise<LocationOption[]> | null = null;

export function getPhilippineProvinces(): Promise<LocationOption[]> {
  if (!provincePromise) {
    provincePromise = getLocations('/locations/provinces')
      .catch((error) => {
        provincePromise = null;
        throw error;
      });
  }
  return provincePromise;
}

export function getCitiesForProvince(provinceCode: string, provinceType: 'province' | 'region' | 'independent' = 'province'): Promise<LocationOption[]> {
  if (provinceType === 'independent') return getLocations('/locations/independent-cities');
  const type = provinceType === 'region' ? 'region' : 'province';
  return getLocations(`/locations/areas/${encodeURIComponent(provinceCode)}/cities-municipalities?type=${type}`);
}

export function getBarangaysForCity(cityCode: string): Promise<LocationOption[]> {
  return getLocations(`/locations/cities-municipalities/${encodeURIComponent(cityCode)}/barangays`);
}
