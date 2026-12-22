import { duplexPair } from 'node:stream'
import { createServer } from '../server.mjs'
import http from 'node:http'
import net from 'node:net'
import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import { once } from 'node:events'
import { mkdtempSync, mkdirSync, writeFileSync, readFileSync, rmSync } from 'node:fs'

const host = '127.0.0.1'
const cookie = 'x=y; Path=/; HttpOnly'
const usage = 'upload=1; download=2; total=3'
const identity = {Authorization:'Bearer TESTTOKEN', Origin:'https://shell.example.invalid'}
const stub = http.createServer((req,res) => {
  res.setHeader('Content-Type','application/json')
  switch (req.url) {
    case '/s/TESTTOKEN':
      return res.writeHead(200, {'Content-Type':'text/plain', 'subscription-userinfo':usage,
        'profile-title':'Example', 'Set-Cookie':cookie, 'Cache-Control':'private, no-store'}).end('subscription')
    case '/api/v1/user/info': return res.writeHead(403).end('{}')
    case '/api/v1/guest/comm/config': return res.end('{"data":{}}')
    case '/api/echo':
    case '/browser-api/echo': {
      let body = ''
      req.on('data', data => body += data)
      return req.on('end', () => res.end(JSON.stringify({Authorization:req.headers.authorization,
        Origin:req.headers.origin, method:req.method, body})))
    }
    case '/api/slow': return setTimeout(() => res.end('{}'),3000).unref()
    case '/api/redir': return res.writeHead(302,{Location:'/api/v1/guest/comm/config'}).end()
    case '/api/boom': return res.writeHead(500).end('{"error":true}')
    default: res.writeHead(404).end()
  }
})
const sockets = new Set()
stub.on('connection', s => { sockets.add(s); s.on('close', () => sockets.delete(s)) })
let handshake
stub.on('upgrade', (req,socket) => {
  handshake = req
  socket.on('error', () => socket.destroy())
  if (req.url === '/api/slow-upgrade') return socket.resume()
  if (req.url === '/api/refuse') return socket.end('HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\n\r\n')
  socket.write('HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: websocket\r\n\r\n')
  socket.pipe(socket)
})
const dir = mkdtempSync('./.fixture-')
mkdirSync(dir + '/assets')
writeFileSync(dir + '/index.html','<main>shell</main>')
writeFileSync(dir + '/assets/app.deadbeef.js','example')
// Restricted runners may forbid bind(). Keep both HTTP parsers and the wire format.
function wire(server) {
  const [client, peer] = duplexPair()
  for (const stream of [client,peer]) {
    let timer
    stream.setTimeout = (ms, fn) => {
      clearTimeout(timer)
      if (fn) stream.once('timeout',fn)
      if (ms) timer = setTimeout(() => stream.emit('timeout'),ms)
      return stream
    }
    stream.setNoDelay = stream.setKeepAlive = () => stream
    stream.on('close', () => {
      clearTimeout(timer)
      if (stream === peer) client.destroy()
      else peer.destroy()
    })
  }
  server.emit('connection',peer)
  return client
}
let child, local
let port, total = 0, passed = 0
async function test(name, run) {
  total++
  try { await run(); passed++; console.log('PASS', name) }
  catch (error) { console.error('FAIL', name, error); process.exitCode = 1 }
}
function request(path, body) {
  return new Promise((resolve,reject) => {
    const req = http.request({host,port,path,...(local ? {createConnection:() => wire(local)} : {agent:false}),headers:identity,method:body?'POST':'GET'}, res => {
      let data = ''
      res.on('data', chunk => data += chunk)
      res.on('error',reject)
      res.on('end', () => resolve({status:res.statusCode, headers:res.headers, body:data}))
    })
    req.on('error',reject).setTimeout(2400, () => req.destroy(new Error('HTTP hang')))
    req.end(body)
  })
}
function upgrade(path = '/api/socket') {
  return new Promise((resolve,reject) => {
    let data = ''
    const socket = local ? wire(local) : net.connect(port,host)
    socket.write([
      'GET ' + path + ' HTTP/1.1','Host: localhost','Connection: Upgrade','Upgrade: websocket',
      'Authorization: ' + identity.Authorization,'Origin: ' + identity.Origin,'',''
    ].join('\r\n'))
    const timer = setTimeout(() => socket.destroy(new Error('Upgrade hang')),2200)
    socket.on('error',reject)
    socket.on('data', chunk => {
      const first = !data
      data += chunk
      if (first) socket.write('ping')
      if (data.endsWith('\r\n\r\nping')) socket.destroy()
    })
    socket.on('close', () => { clearTimeout(timer); resolve(data) })
  })
}
try {
  try {
    stub.listen(0, host)
    await once(stub, 'listening')
  } catch (error) {
    if (error.code !== 'EPERM') throw error
    console.log('TCP bind denied (EPERM), using in-memory HTTP streams')
    local = createServer({dist:dir,timeout:500,connect:() => wire(stub)})
  }
  if (!local) {
    child = spawn(process.execPath, ['server.mjs'], {stdio:['ignore','pipe','inherit'],env:{
      ...process.env, PORT:'0', SHELL_DIST:dir, SHELL_PROXY_TIMEOUT_MS:'500',
      SHELL_UPSTREAM:'http://'+host+':'+stub.address().port
    }})
    const [line] = await once(child.stdout,'data',{signal:AbortSignal.timeout(4000)})
    port = Number(String(line).trim().split(' ').pop())
  }
  const sub = await request('/s/TESTTOKEN')
  await test('subscription body and type', () => {
    assert.equal(sub.status,200); assert.equal(sub.body,'subscription')
    assert.equal(sub.headers['content-type'],'text/plain')
    assert.equal(sub.headers['profile-title'],'Example')
  })
  await test('API errors', async () => {
    assert.equal((await request('/api/v1/user/info')).status,403)
    assert.equal((await request('/api/boom')).status,500)
  })
  await test('subscription usage', () => assert.equal(sub.headers['subscription-userinfo'],usage))
  await test('cookie', () => assert.deepEqual(sub.headers['set-cookie'],[cookie]))
  await test('cache passthrough', async () => {
    assert.equal(sub.headers['cache-control'],'private, no-store')
    const config = await request('/api/v1/guest/comm/config')
    assert.equal(config.status,200); assert.equal(config.headers['cache-control'],undefined)
  })
  await test('redirect and failure stay intact', async () => {
    const redirect = await request('/api/redir')
    assert.equal(redirect.status,302); assert.equal(redirect.headers.location,'/api/v1/guest/comm/config')
    const failure = await request('/api/boom')
    assert.equal(failure.status,500); assert.equal(failure.body,'{"error":true}')
    assert.equal(failure.headers.location,undefined)
  })
  await test('POST and identity', async () => {
    for (const path of ['/api/echo','/browser-api/echo'])
      assert.deepEqual(JSON.parse((await request(path,'payload')).body),{...identity,method:'POST',body:'payload'})
  })
  await test('static ownership', async () => {
    const page = await request('/deep/link')
    assert.equal(page.status,200); assert.equal(page.body,'<main>shell</main>')
    assert.equal(page.headers['cache-control'],'no-store')
    assert.equal((await request('/assets/app.deadbeef.js')).headers['cache-control'],'public, max-age=31536000, immutable')
    for (const path of ['/assets/missing','/runtime-config.js','/s/missing','/api/missing'])
      assert.equal((await request(path)).status,404)
  })
  await test('HTTP timeout', async () => {
    const start = Date.now()
    assert.equal((await request('/api/slow')).status,502)
    assert.ok(Date.now()-start < 2000)
  })
  await test('WS handshake and tunneled bytes', async () => {
    assert.match(await upgrade(),/^HTTP\/1.1 101[\s\S]*ping$/)
    assert.equal(handshake.url,'/api/socket')
  })
  await test('WS identity', () => assert.equal(handshake.headers.authorization,identity.Authorization))
  await test('WS timeout', async () => {
    const start = Date.now()
    assert.equal(await upgrade('/api/slow-upgrade'),'')
    assert.equal(handshake.url,'/api/slow-upgrade')
    assert.ok(Date.now()-start >= 400 && Date.now()-start < 2000)
  })
  await test('WS Origin', async () => {
    await upgrade()
    assert.equal(handshake.headers.origin,identity.Origin)
  })
  await test('WS reconnect', async () => {
    for (let i=0;i<2;i++) assert.match(await upgrade(),/^HTTP\/1.1 101[\s\S]*ping$/)
  })
  await test('WS refusal closes socket', async () => assert.equal(await upgrade('/api/refuse'),''))
  await test('WS upgrade outside proxy prefixes is refused locally', async () => {
    for (const path of ['/internal/socket','/ws','/api','/assets/socket.js']) {
      handshake = undefined
      assert.equal(await upgrade(path),'')
      assert.equal(handshake,undefined)
    }
  })
  await test('WS upgrade still tunnels after refusal', async () => {
    assert.match(await upgrade(),/^HTTP\/1.1 101[\s\S]*ping$/)
    assert.equal(handshake.url,'/api/socket')
  })
  await test('health probe and no POST retry', () => {
    const src = readFileSync('src/app.js','utf8')
    assert.doesNotMatch(src,/method:\s*['"]POST['"][\s\S]{0,200}retry/)
    assert.ok(src.includes('/api/v1/guest/comm/config'))
  })
  console.log(`CONTRACT TESTS: ${passed}/${total} PASS`)
} finally {
  child?.kill()
  for (const socket of sockets) socket.destroy()
  stub.close()
  rmSync(dir,{recursive:true,force:true})
}
