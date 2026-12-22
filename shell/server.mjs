import http from 'node:http'
import { readFile } from 'node:fs/promises'
import { join, extname } from 'node:path'

export function createServer({dist = process.env.SHELL_DIST || './dist',
  timeout = Number(process.env.SHELL_PROXY_TIMEOUT_MS || 10000), connect} = {}) {
  const upstream = new URL(process.env.SHELL_UPSTREAM || 'http://127.0.0.1:7001')

  const types = {'.html':'text/html', '.js':'text/javascript', '.css':'text/css'}
  function forward(req) {
    return http.request(upstream, {
      method:req.method, path:req.url, headers:req.rawHeaders, ...(connect ? {createConnection:connect} : {agent:false})
    })
  }
  function proxy(req, res) {
    const out = forward(req)
    function fail() {
      if (res.headersSent) return res.destroy()
      res.writeHead(502, {'Content-Type':'text/plain'})
      res.end('Bad Gateway')
    }
    out.setTimeout(timeout, () => out.destroy(new Error('Upstream timeout')))
    out.on('error', fail)
    res.on('close', () => out.destroy())
    out.on('response', incoming => {
      res.sendDate = false
      res.writeHead(incoming.statusCode, incoming.rawHeaders)
      incoming.on('error', () => res.destroy())
      incoming.pipe(res)
    })
    req.pipe(out)
  }
  const PROXY_PATH = /^\/(s|api|browser-api)\//
  const server = http.createServer(async (req, res) => {
    const path = req.url.split('?')[0]
    if (PROXY_PATH.test(path)) return proxy(req, res)
    if (!['GET','HEAD'].includes(req.method)) return res.writeHead(405).end()
    const asset = path.startsWith('/assets/')
    if (asset && !/^\/assets\/(?:[\w-][\w.-]*\/)*[\w-][\w.-]*$/.test(path))
      return res.writeHead(404).end()
    const file = asset || ['/runtime-config.js','/404.html','/502.html'].includes(path)
      ? path : '/index.html'
    try {
      const data = await readFile(join(dist, file))
      res.writeHead(200, {
        'Content-Type': types[extname(file)] || 'application/octet-stream',
        'Cache-Control':asset ? 'public, max-age=31536000, immutable' : 'no-store'
      })
      res.end(data)
    } catch { res.writeHead(404).end() }
  })
  server.on('upgrade', (req, client, head) => {
    // Upgrade requests must obey the same routing policy as plain HTTP:
    // only the /s/, /api/ and /browser-api/ prefixes may reach the panel.
    // Anything else is refused locally without contacting the upstream.
    if (!PROXY_PATH.test(req.url.split('?')[0])) return client.destroy()
    const out = forward(req)
    const timer = setTimeout(() => out.destroy(new Error('Upgrade timeout')), timeout)
    client.on('error', () => client.destroy())
    client.on('close', () => { clearTimeout(timer); out.destroy() })
    out.on('error', () => client.destroy())
    out.on('response', response => { response.destroy(); client.destroy() })
    out.on('upgrade', (response, remote, rest) => {
      clearTimeout(timer)
      if (client.destroyed || response.statusCode !== 101) {
        remote.destroy()
        return client.destroy()
      }
      remote.on('error', () => remote.destroy())
      remote.on('close', () => client.destroy())
      client.on('close', () => remote.destroy())
      const headers = response.rawHeaders
      client.write('HTTP/1.1 101 ' + response.statusMessage + '\r\n')
      for (let i = 0; i < headers.length; i += 2)
        client.write(headers[i] + ': ' + headers[i+1] + '\r\n')
      client.write('\r\n')
      if (rest.length) client.write(rest)
      if (head.length) remote.write(head)
      client.pipe(remote).pipe(client)
    })
    out.end()
  })
  return server
}

if (import.meta.main) {
  const server = createServer()
  server.listen(Number(process.env.PORT || 8080), '127.0.0.1', () =>
    console.log('Listening on', server.address().port))
}
