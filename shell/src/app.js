'use strict'
const $ = selector => document.querySelector(selector)
const config = window.__SUZU_OPS__ || {}
const bootVersion = config.version
const brand = config.site_name || '用户中心'
$('#brand').textContent = document.title = brand
if (!window.__SUZU_OPS__) {
  console.warn('Missing runtime configuration')
  $('#warning').hidden = false
}

async function cleanup() {
  const jobs = []
  if ('caches' in window) jobs.push(caches.keys().then(keys => Promise.all(keys.map(k => caches.delete(k)))))
  if ('serviceWorker' in navigator) jobs.push(navigator.serviceWorker.getRegistrations()
    .then(items => Promise.all(items.map(item => item.unregister()))))
  await Promise.all(jobs)
}
cleanup().catch(console.warn)
$('#update').onclick = () => location.reload()
setInterval(async () => {
  try {
    const res = await fetch('/runtime-config.js', {cache:'no-store'})
    if (!res.ok) return
    const match = (await res.text()).match(/window\.__SUZU_OPS__\s*=\s*(\{[\s\S]*\})\s*;?\s*$/)
    if (match && JSON.parse(match[1]).version !== bootVersion) $('#update').hidden = false
  } catch (error) { console.warn(error) }
}, 60000)

async function api(path, options = {}) {
  const session = (document.cookie.match(/(?:^|;\s*)suzu_auth_session=([^;]*)/) || [])[1] || ''
  const headers = new Headers(options.headers)
  // DB-02: the credential travels in the httpOnly suzu_auth_token
  // cookie; the bridge server-side requires this header (CSRF guard).
  headers.set('X-Requested-With', 'XMLHttpRequest')
  const res = await fetch(path, {...options, headers, cache:'no-store', redirect:'error'})
  if (!res.ok) {
    if (path.startsWith('/api/v1/user/') && [401,403].includes(res.status)
        && ((document.cookie.match(/(?:^|;\s*)suzu_auth_session=([^;]*)/) || [])[1] || '') === session) {
      location.hash = '#/login'
    }
    throw new Error('请求失败（HTTP ' + res.status + '）')
  }
  const result = await res.json()
  if (result.status === 'fail' || result.status === 'error') throw new Error(result.message || '请求失败')
  return result.data
}
async function health() {
  $('#health button').disabled = true
  try {
    await api('/api/v1/guest/comm/config', {signal:AbortSignal.timeout(10000)})
    $('#health').hidden = true
  } catch { $('#health').hidden = false }
  finally { $('#health button').disabled = false }
}
$('#health button').onclick = health
health()

function add(parent, tag, text = '', href) {
  const node = document.createElement(tag)
  node.textContent = text
  if (href) node.href = href
  parent.append(node)
  return node
}
function failure(page, error) {
  add(page, 'p', error.message).className = 'error'
}
function authForm(page, action) {
  const label = action === 'login' ? '登录' : '注册'
  add(page, 'h1', label)
  const form = add(page, 'form')
  for (const [name, title] of [['email','邮箱'], ['password','密码']]) {
    const input = add(add(form, 'label', title), 'input')
    input.name = input.type = name
    input.required = true
  }
  const button = add(form, 'button', label)
  form.onsubmit = async event => {
    event.preventDefault()
    if (button.disabled) return
    button.disabled = true
    page.querySelector('.error')?.remove()
    try {
      const data = await api('/api/v1/passport/auth/' + action, {
        method:'POST', body:new FormData(form)
      })
      if (!data?.auth_data) throw new Error('未收到登录凭据')
      // DB-02: the login response set the httpOnly session cookie;
      // the token is not persisted in JS-readable storage.
      location.hash = '#/dashboard'
    } catch (error) { failure(page, error) }
    finally { button.disabled = false }
  }
}
async function dashboard(page) {
  add(page, 'h1', '我的订阅')
  const info = await api('/api/v1/user/info')
  add(page, 'p', info.email)
  const url = (await api('/api/v1/user/getSubscribe')).subscribe_url
  if (!url) return add(page, 'p', '暂无订阅')
  add(page, 'p', url)
  const links = add(page, 'section')
  const encoded = encodeURIComponent(url)
  for (const [name, href] of Object.entries({
    Clash:'clash://install-config?url=' + encoded,
    'sing-box':'sing-box://import-remote-profile?url=' + encoded,
    Surge:'surge:///install-config?url=' + encoded,
    Stash:'stash://install-config?url=' + encoded
  })) add(links, 'a', '导入 ' + name, href)
}
let timer
async function order(page, trade) {
  const query = '?trade_no=' + encodeURIComponent(trade)
  const detail = await api('/api/v1/user/order/detail' + query)
  add(page, 'h1', '订单 ' + detail.trade_no)
  if (detail.plan?.name) add(page, 'p', detail.plan.name)
  const status = add(page, 'p', '正在查询状态…')
  async function check() {
    if (!page.isConnected) return
    try {
      const value = await api('/api/v1/user/order/check' + query)
      if (!page.isConnected) return
      const code = Number(value)
      if (value == null || !/^\d+$/.test(String(value))) throw new Error('订单状态无效')
      status.textContent = ['待支付','开通中','已取消','已完成','已折抵'][code] ?? '状态 ' + code
      if (code === 0) timer = setTimeout(check, 3000)
    } catch (error) {
      status.textContent = '状态查询中断'
      failure(page, error)
    }
  }
  await check()
}
async function route() {
  clearTimeout(timer)
  const path = location.hash.slice(1).split('?')[0] || '/'
  const page = document.createElement('div')
  $('#app').replaceChildren(page)
  try {
    if (path === '/') {
      add(page, 'h1', brand)
      add(page, 'h2', '客户端下载')
      const links = add(page, 'section')
      for (const [label, url] of Object.entries(config.download_urls || {})) {
        if (!url) continue
        let protocol
        try { protocol = new URL(url, location.href).protocol } catch { continue }
        if (/^https?:$/.test(protocol)) add(links, 'a', label, url)
      }
      if (!links.childElementCount) add(page, 'p', '暂无下载链接')
    } else if (['/login','/register'].includes(path)) authForm(page, path.slice(1))
    else if (path === '/dashboard') await dashboard(page)
    else if (path === '/plans' || path === '/orders') {
      const plans = path === '/plans'
      add(page, 'h1', plans ? '套餐' : '我的订单')
      const items = await api(plans ? '/api/v1/user/plan/fetch' : '/api/v1/user/order/fetch')
      if (!Array.isArray(items)) throw new Error('数据格式无效')
      if (!items.length) add(page, 'p', '暂无记录')
      for (const item of items) {
        const row = add(page, 'article')
        if (plans) add(row, 'strong', item.name)
        else add(row, 'a', item.trade_no, '#/order/' + encodeURIComponent(item.trade_no))
      }
    } else if (/^\/order\/[^/]+$/.test(path)) await order(page, decodeURIComponent(path.slice(7)))
    else add(page, 'h1', '页面不存在')
  } catch (error) { failure(page, error) }
}
window.addEventListener('hashchange', route)
route()
