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
  html = html.replace('/assets/' + file, '/' + path)
}
emit('index.html', html)
for (const page of ['404.html','502.html']) emit(page, read('src/' + page))
emit('runtime-config.example.js', `// EXAMPLE ONLY
window.__SUZU_OPS__ = {"version":1,"site_name":"示例服务","download_urls":{"desktop":"/download/example"}};
`)
const path = 'dist/BUILD-MANIFEST.json'
writeFileSync(path, JSON.stringify(manifest, null, 2) + '\n')
console.log(path)
