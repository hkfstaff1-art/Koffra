/**
 * Générateur de QR code minimal, sans dépendance (mode octets, correction d'erreur M,
 * versions 1 à 10 : jusqu'à 213 octets, largement assez pour une adresse otpauth://).
 * Algorithme d'après la norme ISO/IEC 18004 et l'implémentation de référence de Nayuki (MIT).
 * Tout est calculé localement : le secret de double authentification ne sort jamais du navigateur.
 */

// Correction M : codewords d'erreur par bloc et nombre de blocs, indexés par version.
const ECC_PER_BLOCK = [-1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26]
const NUM_BLOCKS = [-1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5]
const MAX_VERSION = 10
const FORMAT_ECL_M = 0

const bit = (value: number, i: number) => ((value >>> i) & 1) !== 0

function rawDataModules(ver: number): number {
  let result = (16 * ver + 128) * ver + 64
  if (ver >= 2) {
    const numAlign = Math.floor(ver / 7) + 2
    result -= (25 * numAlign - 10) * numAlign - 55
    if (ver >= 7) result -= 36
  }
  return result
}

const table = (t: number[], ver: number) => t[ver] ?? 0
const dataCodewords = (ver: number) => Math.floor(rawDataModules(ver) / 8) - table(ECC_PER_BLOCK, ver) * table(NUM_BLOCKS, ver)

function gfMul(x: number, y: number): number {
  let z = 0
  for (let i = 7; i >= 0; i--) {
    z = (z << 1) ^ ((z >>> 7) * 0x11d)
    z ^= ((y >>> i) & 1) * x
  }
  return z
}

function rsDivisor(degree: number): number[] {
  const result = new Array<number>(degree).fill(0)
  result[degree - 1] = 1
  let root = 1
  for (let i = 0; i < degree; i++) {
    for (let j = 0; j < degree; j++) {
      result[j] = gfMul(result[j] ?? 0, root) ^ (j + 1 < degree ? (result[j + 1] ?? 0) : 0)
    }
    root = gfMul(root, 0x02)
  }
  return result
}

function rsRemainder(data: number[], divisor: number[]): number[] {
  const result = divisor.map(() => 0)
  for (const b of data) {
    const factor = b ^ (result.shift() ?? 0)
    result.push(0)
    divisor.forEach((coef, i) => (result[i] = (result[i] ?? 0) ^ gfMul(coef, factor)))
  }
  return result
}

/** Matrice de modules (true = noir), sans zone de silence. */
export function qrMatrix(text: string): boolean[][] {
  const bytes = Array.from(new TextEncoder().encode(text))

  // 1. Plus petite version qui contient les données
  let ver = 1
  for (; ver <= MAX_VERSION; ver++) {
    const countBits = ver <= 9 ? 8 : 16
    if (4 + countBits + bytes.length * 8 <= dataCodewords(ver) * 8) break
  }
  if (ver > MAX_VERSION) throw new Error('Texte trop long pour le QR code')

  // 2. Flux de bits : mode octets, longueur, données, terminaison, remplissage
  const bits: number[] = []
  const push = (value: number, len: number) => {
    for (let i = len - 1; i >= 0; i--) bits.push((value >>> i) & 1)
  }
  push(0b0100, 4)
  push(bytes.length, ver <= 9 ? 8 : 16)
  bytes.forEach((b) => push(b, 8))
  const capacity = dataCodewords(ver) * 8
  push(0, Math.min(4, capacity - bits.length))
  push(0, (8 - (bits.length % 8)) % 8)
  for (let pad = 0xec; bits.length < capacity; pad ^= 0xec ^ 0x11) push(pad, 8)
  const data: number[] = []
  for (let i = 0; i < bits.length; i += 8) data.push(parseInt(bits.slice(i, i + 8).join(''), 2))

  // 3. Blocs, correction d'erreur Reed-Solomon, entrelacement
  const numBlocks = table(NUM_BLOCKS, ver)
  const eccLen = table(ECC_PER_BLOCK, ver)
  const raw = Math.floor(rawDataModules(ver) / 8)
  const numShort = numBlocks - (raw % numBlocks)
  const shortLen = Math.floor(raw / numBlocks)
  const divisor = rsDivisor(eccLen)
  const blocks: number[][] = []
  for (let i = 0, k = 0; i < numBlocks; i++) {
    const dat = data.slice(k, k + shortLen - eccLen + (i < numShort ? 0 : 1))
    k += dat.length
    const ecc = rsRemainder(dat, divisor)
    if (i < numShort) dat.push(0)
    blocks.push(dat.concat(ecc))
  }
  const codewords: number[] = []
  for (let i = 0; i < shortLen + 1; i++) {
    blocks.forEach((block, j) => {
      if (i !== shortLen - eccLen || j >= numShort) codewords.push(block[i] ?? 0)
    })
  }

  // 4. Motifs fixes
  const size = ver * 4 + 17
  // Grilles à plat : index = y * size + x
  const modules = new Uint8Array(size * size)
  const isFunction = new Uint8Array(size * size)
  const setFunction = (x: number, y: number, dark: boolean) => {
    modules[y * size + x] = dark ? 1 : 0
    isFunction[y * size + x] = 1
  }

  for (let i = 0; i < size; i++) {
    setFunction(6, i, i % 2 === 0)
    setFunction(i, 6, i % 2 === 0)
  }
  const finders: [number, number][] = [
    [3, 3],
    [size - 4, 3],
    [3, size - 4],
  ]
  for (const [cx, cy] of finders) {
    for (let dy = -4; dy <= 4; dy++) {
      for (let dx = -4; dx <= 4; dx++) {
        const dist = Math.max(Math.abs(dx), Math.abs(dy))
        const x = cx + dx
        const y = cy + dy
        if (x >= 0 && x < size && y >= 0 && y < size) setFunction(x, y, dist !== 2 && dist !== 4)
      }
    }
  }
  const align: number[] = []
  if (ver > 1) {
    const numAlign = Math.floor(ver / 7) + 2
    const step = Math.floor((ver * 8 + numAlign * 3 + 5) / (numAlign * 4 - 4)) * 2
    align.push(6)
    for (let pos = size - 7; align.length < numAlign; pos -= step) align.splice(1, 0, pos)
  }
  const last = align.length - 1
  align.forEach((ax, i) =>
    align.forEach((ay, j) => {
      if ((i === 0 && j === 0) || (i === 0 && j === last) || (i === last && j === 0)) return
      for (let dy = -2; dy <= 2; dy++) {
        for (let dx = -2; dx <= 2; dx++) setFunction(ax + dx, ay + dy, Math.max(Math.abs(dx), Math.abs(dy)) !== 1)
      }
    }),
  )

  const drawFormat = (mask: number) => {
    const value = (FORMAT_ECL_M << 3) | mask
    let rem = value
    for (let i = 0; i < 10; i++) rem = (rem << 1) ^ ((rem >>> 9) * 0x537)
    const f = ((value << 10) | rem) ^ 0x5412
    for (let i = 0; i <= 5; i++) setFunction(8, i, bit(f, i))
    setFunction(8, 7, bit(f, 6))
    setFunction(8, 8, bit(f, 7))
    setFunction(7, 8, bit(f, 8))
    for (let i = 9; i < 15; i++) setFunction(14 - i, 8, bit(f, i))
    for (let i = 0; i < 8; i++) setFunction(size - 1 - i, 8, bit(f, i))
    for (let i = 8; i < 15; i++) setFunction(8, size - 15 + i, bit(f, i))
    setFunction(8, size - 8, true)
  }
  drawFormat(0) // réserve les emplacements

  if (ver >= 7) {
    let rem = ver
    for (let i = 0; i < 12; i++) rem = (rem << 1) ^ ((rem >>> 11) * 0x1f25)
    const v = (ver << 12) | rem
    for (let i = 0; i < 18; i++) {
      const a = size - 11 + (i % 3)
      const b = Math.floor(i / 3)
      setFunction(a, b, bit(v, i))
      setFunction(b, a, bit(v, i))
    }
  }

  // 5. Placement en zigzag
  let n = 0
  for (let right = size - 1; right >= 1; right -= 2) {
    if (right === 6) right = 5
    for (let vert = 0; vert < size; vert++) {
      for (let j = 0; j < 2; j++) {
        const x = right - j
        const upward = ((right + 1) & 2) === 0
        const y = upward ? size - 1 - vert : vert
        if (!isFunction[y * size + x] && n < codewords.length * 8) {
          modules[y * size + x] = bit(codewords[n >>> 3] ?? 0, 7 - (n & 7)) ? 1 : 0
          n++
        }
      }
    }
  }

  // 6. Masque : celui qui donne la plus faible pénalité (règles 1, 2 et 4 de la norme)
  const masked = (mask: number) => {
    const out = modules.slice()
    for (let y = 0; y < size; y++) {
      for (let x = 0; x < size; x++) {
        if (isFunction[y * size + x]) continue
        let invert: boolean
        switch (mask) {
          case 0: invert = (x + y) % 2 === 0; break
          case 1: invert = y % 2 === 0; break
          case 2: invert = x % 3 === 0; break
          case 3: invert = (x + y) % 3 === 0; break
          case 4: invert = (Math.floor(x / 3) + Math.floor(y / 2)) % 2 === 0; break
          case 5: invert = ((x * y) % 2) + ((x * y) % 3) === 0; break
          case 6: invert = (((x * y) % 2) + ((x * y) % 3)) % 2 === 0; break
          default: invert = (((x + y) % 2) + ((x * y) % 3)) % 2 === 0
        }
        if (invert) out[y * size + x] = 1 - (out[y * size + x] ?? 0)
      }
    }
    return out
  }
  const penalty = (g: Uint8Array) => {
    const at = (y: number, x: number) => g[y * size + x]
    let score = 0
    for (let a = 0; a < size; a++) {
      for (const horizontal of [true, false]) {
        let run = 1
        for (let b = 1; b <= size; b++) {
          const same = b < size && (horizontal ? at(a, b) === at(a, b - 1) : at(b, a) === at(b - 1, a))
          if (same) run++
          else {
            if (run >= 5) score += run - 2
            run = 1
          }
        }
      }
    }
    for (let y = 0; y < size - 1; y++) {
      for (let x = 0; x < size - 1; x++) {
        const c = at(y, x)
        if (c === at(y, x + 1) && c === at(y + 1, x) && c === at(y + 1, x + 1)) score += 3
      }
    }
    const dark = g.reduce((s, v) => s + v, 0)
    score += Math.floor(Math.abs(dark * 20 - size * size * 10) / (size * size)) * 10
    return score
  }

  let best = modules
  let bestScore = Infinity
  for (let mask = 0; mask < 8; mask++) {
    drawFormat(mask)
    const candidate = masked(mask)
    const score = penalty(candidate)
    if (score < bestScore) {
      best = candidate
      bestScore = score
    }
  }
  return Array.from({ length: size }, (_, y) => Array.from(best.subarray(y * size, (y + 1) * size), (v) => v === 1))
}

/** Chemin SVG (un carré par module noir), avec une zone de silence de 4 modules. */
export function qrSvgPath(text: string): { path: string; size: number } {
  const m = qrMatrix(text)
  const parts: string[] = []
  m.forEach((row, y) => row.forEach((dark, x) => void (dark && parts.push(`M${x + 4} ${y + 4}h1v1h-1z`))))
  return { path: parts.join(''), size: m.length + 8 }
}
