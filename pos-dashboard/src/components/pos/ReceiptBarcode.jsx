import { useMemo } from 'react'

// ---- Code 128 (subset B) --------------------------------------------------
// Deterministic, dependency-free SVG barcode. Encodes the value as Code 128-B
// (the common subset for ASCII 32–127) including the start, a modulo-103
// checksum and the stop pattern. Produces a genuinely scannable barcode that
// also renders cleanly in a print dialog.

// The 107 Code 128 patterns (11-bit bar/space widths per symbol).
const PATTERNS = [
  '11011001100', '11001101100', '11001100110', '10010011000', '10010001100',
  '10001001100', '10011001000', '10011000100', '10001100100', '11001001000',
  '11001000100', '11000100100', '10110011100', '10011011100', '10011001110',
  '10111001100', '10011101100', '10011100110', '11001110010', '11001011100',
  '11001001110', '11011100100', '11001110100', '11101101110', '11101001100',
  '11100101100', '11100100110', '11101100100', '11100110100', '11100110010',
  '11011011000', '11011000110', '11000110110', '10100011000', '10001011000',
  '10001000110', '10110001000', '10001101000', '10001100010', '11010001000',
  '11000101000', '11000100010', '10110111000', '10110001110', '10001101110',
  '10111011000', '10111000110', '10001110110', '11101110110', '11010001110',
  '11000101110', '11011101000', '11011100010', '11011101110', '11101011000',
  '11101000110', '11100010110', '11101101000', '11101100010', '11100011010',
  '11101111010', '11001000010', '11110001010', '10100110000', '10100001100',
  '10010110000', '10010000110', '10000101100', '10000100110', '10110010000',
  '10110000100', '10011010000', '10011000010', '10000110100', '10000110010',
  '11000010010', '11001010000', '11110111010', '11000010100', '10001111010',
  '10100111100', '10010111100', '10010011110', '10111100100', '10011110100',
  '10011110010', '11110100100', '11110010100', '11110010010', '11011011110',
  '11011110110', '11110110110', '10101111000', '10100011110', '10001011110',
  '10111101000', '10111100010', '11110101000', '11110100010', '10111011110',
  '10111101110', '11101011110', '11110101110', '11010000100', '11010010000',
  '11010011100', '1100011101011', // 106 = stop (13 bits, includes termination bar)
]

function encodeB(value) {
  const str = String(value ?? '')
  const codes = [104] // Start Code B
  for (let i = 0; i < str.length; i++) {
    const c = str.charCodeAt(i)
    if (c < 32 || c > 127) return null // Code B only supports ASCII 32-127
    codes.push(c - 32)
  }
  let sum = codes[0]
  for (let i = 1; i < codes.length; i++) sum += codes[i] * i
  codes.push(sum % 103)
  codes.push(106) // stop
  return codes
}

/**
 * A scannable Code 128-B barcode rendered as inline SVG.
 * `width` is the CSS width; bars are proportionally scaled to fill it.
 */
export default function ReceiptBarcode({ value, width = 180, height = 40 }) {
  const svg = useMemo(() => {
    const codes = encodeB(value)
    if (!codes) return null
    const bits = codes.map((c) => PATTERNS[c] ?? '').join('')
    const barW = width / bits.length
    const bars = []
    let x = 0
    for (let i = 0; i < bits.length; i++) {
      if (bits[i] === '1') {
        bars.push(<rect key={i} x={x} y={0} width={barW * 1.02} height={height} fill="#000" />)
      }
      x += barW
    }
    return <svg width={width} height={height} role="img" aria-label={`Barcode ${value}`} className="block">{bars}</svg>
  }, [value, width, height])

  return <div className="flex flex-col items-center gap-1">{svg}</div>
}
