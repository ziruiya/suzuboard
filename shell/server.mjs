import http from 'node:http'
import { readFile } from 'node:fs/promises'
import { join, extname } from 'node:path'

export function createServer({dist = process.env.SHELL_DIST || './dist',
  timeout = Number(process.env.SHELL_PROXY_TIMEOUT_MS || 10000), connect} = {}) {
  const upstream = new URL(process.env.SHELL_UPSTREAM || 'http://127.0.0.1:7001')
  const agent = new http.Agent({keepAlive:true})

  const types = {'.html':'text/html', '.js':'text/javascript', '.css':'text/css'}
  const securityHeaders = {
    'X-Content-Type-Options':'nosniff',
    'Referrer-Policy':'same-origin',
    'Content-Security-Policy':"frame-ancestors 'self'"
  }
  function forward(req) {
    return http.request(upstream, {
      method:req.method, path:req.url, headers:req.rawHeaders, ...(connect ? {createConnection:connect} : {agent})
    })
  }
  async function errorPage(res, status, page, fallback) {
    if (res.headersSent) return res.destroy()
    try {
      const data = await readFile(join(dist, page))
      res.writeHead(status, {'Content-Type':'text/html', ...securityHeaders})
      res.end(data)
    } catch {
      if (res.headersSent) return res.destroy()
      res.writeHead(status, {'Content-Type':'text/plain', ...securityHeaders})
      res.end(fallback)
    }
  }
  function proxy(req, res) {
    const out = forward(req)
    function fail() { errorPage(res, 502, '/502.html', 'Bad Gateway') }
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
    if (/^\/(s|api|browser-api)(?:\/|$)/.test(path)) return proxy(req, res)
    if (!['GET','HEAD'].includes(req.method)) return res.writeHead(405).end()
    const asset = path.startsWith('/assets/')
    if (asset && !/^\/assets\/(?:[\w-][\w.-]*\/)*[\w-][\w.-]*$/.test(path))
      return errorPage(res, 404, '/404.html', 'Not Found')
    const errorStatus = {'/404.html':404, '/502.html':502}[path]
    const file = asset || ['/runtime-config.js','/404.html','/502.html'].includes(path)
      ? path : '/index.html'
    try {
      const data = await readFile(join(dist, file))
      const hashed = /\/[^/]*\.[0-9a-f]{8}\.[^/]+$/.test(file)
      res.writeHead(errorStatus || 200, {
        'Content-Type': types[extname(file)] || 'application/octet-stream',
        'Cache-Control': asset && hashed ? 'public, max-age=31536000, immutable' : 'no-store',
        ...securityHeaders
      })
      res.end(data)
    } catch { errorPage(res, 404, '/404.html', 'Not Found') }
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
