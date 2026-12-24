import { readFileSync as read, writeFileSync, mkdirSync, rmSync } from 'node:fs'
import { execFile } from 'node:child_process'
import { promisify } from 'node:util'
import { createHash } from 'node:crypto'

const hash = data => createHash('sha256').update(data).digest('hex')
const files = {}
function emit(path, data) {
  writeFileSync('dist/' + path, data)
  files[path] = hash(data)
}
const manifest = {
  shell_version: read('VERSION', 'utf8').trim(),
  built_at: new Date().toISOString(),
  base_commit: (await promisify(execFile)('git', ['rev-parse', 'HEAD'])).stdout.trim(),
  files
}
rmSync('dist', {recursive:true, force:true})
mkdirSync('dist/assets', {recursive:true})
let html = read('src/index.html', 'utf8')
for (const file of ['app.js', 'styles.css']) {
  const data = read('src/' + file)
  const path = 'assets/' + file.replace('.', '.' + hash(data).slice(0,8) + '.')
  emit(path, data)
  const replaced = html.replace('/assets/' + file, '/' + path)
  if (replaced === html) throw new Error('src/index.html does not reference /assets/' + file)
  html = replaced
}
emit('index.html', html)
for (const page of ['404.html','502.html']) emit(page, read('src/' + page))
const path = 'BUILD-MANIFEST.json'
writeFileSync(path, JSON.stringify(manifest, null, 2) + '\n')
console.log(path)
