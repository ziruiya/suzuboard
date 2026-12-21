// API 基址（部署配置）：默认同源（相对路径），不再写死任何示例/运营地址。
// 如需多基址故障转移，在下方 settings.api.static_base_urls 填入基址列表
// （数组或逗号分隔字符串，第一项为首选）；主题会逐个探活竞速选健康基址，
// 当前基址故障时自动切换（实现见 assets/api-base.js，探活端点为
// /api/v1/guest/comm/config）。基址清单属部署配置，仓库内不写真实运营域名。
window.routerBase = '/'
window.settings = {
  // 站点名称
  title: 'Suzu',
  // 主题色
  theme: {
    color: 'anyway', //可选default、blue、black、darkblue、orange
  },
  // 站点描述
  description: 'Suzu',
  assets_path: '/assets',
  // 版本号
  version: '0.1.1-dev',
  // 登陆背景
  background_url: '',
  // 站点LOGO
  logo: '',
  // API 基址配置（多基址探活/故障转移，见 assets/api-base.js）
  api: {
    url_mode: 'static',
    // 例：static_base_urls: ['https://api-a.example.com', 'https://api-b.example.com']
    static_base_urls: [],
    check_path: '/api/v1/guest/comm/config',
  },
}
// 同步选定本次加载的基址（已缓存的健康基址优先），随后异步探活竞速更新缓存。
if (window.SuzuApiBase && typeof window.SuzuApiBase.bootstrap === 'function') {
  window.SuzuApiBase.bootstrap(window);
}
