import { describe, expect, it } from 'vitest'
import { qrMatrix, qrSvgPath } from './qr'

describe('QR code', () => {
  it('choisit la plus petite version et place les repères', () => {
    const m = qrMatrix('HELLO')
    expect(m).toHaveLength(21) // version 1
    // Repère en haut à gauche : bord noir, anneau blanc, centre noir
    expect(m[0]!.slice(0, 7)).toEqual([true, true, true, true, true, true, true])
    expect(m[1]!.slice(0, 7)).toEqual([true, false, false, false, false, false, true])
    expect(m[3]![3]).toBe(true)
    // Ligne de synchronisation alternée
    expect(m[6]!.slice(8, 13)).toEqual([true, false, true, false, true])
  })

  it('tient une adresse otpauth complète', () => {
    const uri = 'otpauth://totp/KOFFRA%3Aquelquun%40exemple.com?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP&issuer=KOFFRA&algorithm=SHA1&digits=6&period=30'
    const { size, path } = qrSvgPath(uri)
    expect(size).toBe(49 + 8) // version 8 + zone de silence
    expect(path.startsWith('M4 4h1v1h-1z')).toBe(true)
  })

  it('refuse un texte trop long', () => {
    expect(() => qrMatrix('x'.repeat(400))).toThrow()
  })
})
