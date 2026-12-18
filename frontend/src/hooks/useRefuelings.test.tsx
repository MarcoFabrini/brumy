import { describe, it, expect, vi } from 'vitest';
import type { ReactNode } from 'react';
import { act, renderHook } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { authFetch } from '@/api/client';
import { refuelingKeys, useCreateRefueling } from './useRefuelings';

vi.mock('@/api/client', () => ({ authFetch: vi.fn() }));

describe('useCreateRefueling', () => {
  it('invalida anche i dettagli già in cache: il consumo del pieno successivo può cambiare', async () => {
    vi.mocked(authFetch).mockResolvedValue({ id: 9, vehicle: { id: 7 }, refueledAt: '2026-09-05' });
    const qc = new QueryClient();
    qc.setQueryData(refuelingKeys.detail(5), { id: 5 });
    const wrapper = ({ children }: { children: ReactNode }) => <QueryClientProvider client={qc}>{children}</QueryClientProvider>;
    const { result } = renderHook(() => useCreateRefueling(), { wrapper });

    await act(() =>
      result.current.mutateAsync({
        vehicleId: 7, refueledAt: '2026-09-05', km: 44500, liters: '30.00', pricePerLiter: '1.800', fuelType: 'diesel', fullTank: true,
      }),
    );

    expect(qc.getQueryState(refuelingKeys.detail(5))?.isInvalidated).toBe(true);
  });
});
