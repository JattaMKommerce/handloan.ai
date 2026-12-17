/**
 * Packs dist/ into handloan-site.zip for Hostinger (File Manager → upload → Extract).
 * Pure Node, no dependencies: `tar -a` only makes a real zip with Windows' own tar.exe; from Git Bash it
 * silently wrote a tar file named .zip, which Hostinger cannot extract.
 */
import { readdirSync, readFileSync, statSync, writeFileSync } from 'node:fs'
import { join, relative, sep } from 'node:path'
import { deflateRawSync } from 'node:zlib'

const DIST = process.argv[2] || 'dist' // node scripts/package.mjs [folder] [zip]
const OUT = process.argv[3] || 'handloan-site.zip'

const CRC_TABLE = new Uint32Array(256).map((_, n) => {
  let c = n
  for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1
  return c >>> 0
})
function crc32(buf) {
  let c = 0xffffffff
  for (const b of buf) c = CRC_TABLE[(c ^ b) & 0xff] ^ (c >>> 8)
  return (c ^ 0xffffffff) >>> 0
}
const walk = (dir) =>
  readdirSync(dir).flatMap((f) => {
    const p = join(dir, f)
    return statSync(p).isDirectory() ? walk(p) : [p]
  })

const now = new Date()
const dosTime = (now.getHours() << 11) | (now.getMinutes() << 5) | (now.getSeconds() >> 1)
const dosDate = ((now.getFullYear() - 1980) << 9) | ((now.getMonth() + 1) << 5) | now.getDate()

const files = walk(DIST) // includes dotfiles such as .htaccess
const parts = []
const central = []
let offset = 0

for (const path of files) {
  const name = Buffer.from(relative(DIST, path).split(sep).join('/'), 'utf8')
  const data = readFileSync(path)
  const packed = deflateRawSync(data, { level: 9 })
  const deflate = packed.length < data.length
  const body = deflate ? packed : data
  const crc = crc32(data)

  const local = Buffer.alloc(30)
  local.writeUInt32LE(0x04034b50, 0) // local file header
  local.writeUInt16LE(20, 4) // version needed
  local.writeUInt16LE(0x0800, 6) // UTF-8 file names
  local.writeUInt16LE(deflate ? 8 : 0, 8)
  local.writeUInt16LE(dosTime, 10)
  local.writeUInt16LE(dosDate, 12)
  local.writeUInt32LE(crc, 14)
  local.writeUInt32LE(body.length, 18)
  local.writeUInt32LE(data.length, 22)
  local.writeUInt16LE(name.length, 26)
  parts.push(local, name, body)

  const entry = Buffer.alloc(46)
  entry.writeUInt32LE(0x02014b50, 0) // central directory header
  entry.writeUInt16LE(20, 4)
  entry.writeUInt16LE(20, 6)
  entry.writeUInt16LE(0x0800, 8)
  entry.writeUInt16LE(deflate ? 8 : 0, 10)
  entry.writeUInt16LE(dosTime, 12)
  entry.writeUInt16LE(dosDate, 14)
  entry.writeUInt32LE(crc, 16)
  entry.writeUInt32LE(body.length, 20)
  entry.writeUInt32LE(data.length, 24)
  entry.writeUInt16LE(name.length, 28)
  entry.writeUInt32LE(offset, 42)
  central.push(entry, name)

  offset += local.length + name.length + body.length
}

const directory = Buffer.concat(central)
const end = Buffer.alloc(22)
end.writeUInt32LE(0x06054b50, 0) // end of central directory
end.writeUInt16LE(files.length, 8)
end.writeUInt16LE(files.length, 10)
end.writeUInt32LE(directory.length, 12)
end.writeUInt32LE(offset, 16)

writeFileSync(OUT, Buffer.concat([...parts, directory, end]))
console.log(`\n  ${OUT}: ${files.length} files — upload to public_html and Extract\n`)
