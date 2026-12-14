export function getJudulPoli({ sesiTerpilih, daftarAntrian = [], daftarSesi = [], namaPoliFallback = '' }) {
  if (sesiTerpilih?.poli) return sesiTerpilih.poli

  const poliAntrian = [...new Set(daftarAntrian.map(antrian => antrian.poli).filter(poli => poli && poli !== '-'))]
  if (poliAntrian.length === 1) return poliAntrian[0]
  if (poliAntrian.length > 1) return 'Semua Poli'

  const poliSesi = [...new Set(daftarSesi.map(sesi => sesi.poli).filter(poli => poli && poli !== '-'))]
  if (poliSesi.length === 1) return poliSesi[0]
  if (poliSesi.length > 1) return 'Semua Poli'

  return namaPoliFallback || '...'
}
