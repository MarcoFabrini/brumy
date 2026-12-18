import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import i18n from '@/i18n';
import { authFetch } from '@/api/client';
import type { RefuelingResponse } from '@/api/types/refueling';
import { RefuelingDetailPage } from './RefuelingDetailPage';

vi.mock('@/api/client', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/api/client')>()),
  authFetch: vi.fn(),
}));
const mockedAuthFetch = vi.mocked(authFetch);

const refueling: RefuelingResponse = {
  id: 5,
  vehicle: { id: 7, name: 'Golf', brand: 'VW', model: 'Golf' },
  refueledAt: '2026-09-10T00:00:00+00:00',
  km: 45000,
  liters: '40.00',
  pricePerLiter: '1.800',
  totalCost: '72.00',
  fuelType: 'diesel',
  fullTank: true,
  consumption: 16.25,
};

function renderPage(overrides: Partial<RefuelingResponse>) {
  mockedAuthFetch.mockImplementation(async (path: string) => {
    if (path === '/api/refuelings/5') return { ...refueling, ...overrides };
    if (path.startsWith('/api/attachments')) return [];
    throw new Error(`unexpected fetch ${path}`);
  });
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(
    <QueryClientProvider client={qc}>
      <MemoryRouter initialEntries={['/refueling/5']}>
        <Routes>
          <Route path="/refueling/:id" element={<RefuelingDetailPage />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

/** Il valore della riga "Consumo". */
const consumption = async () => (await screen.findByText('Consumo')).nextElementSibling;

describe('RefuelingDetailPage — consumo del pieno', () => {
  beforeEach(async () => {
    mockedAuthFetch.mockReset();
    await i18n.changeLanguage('it');
  });

  it('mostra i km/l dal pieno precedente', async () => {
    renderPage({});
    expect(await consumption()).toHaveTextContent('16,25 km/l');
  });

  it('rifornimento parziale: si calcola al prossimo pieno', async () => {
    renderPage({ fullTank: false, consumption: null });
    expect(await consumption()).toHaveTextContent('Si calcola al prossimo pieno');
  });

  it('pieno senza un intervallo valido: dice cosa manca', async () => {
    renderPage({ consumption: null });
    expect(await consumption()).toHaveTextContent('Serve un pieno precedente valido');
  });
});
