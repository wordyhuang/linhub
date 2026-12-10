/**
 * lin-crm 公共组件库（FE-01，落 public/lgg/lin-crm/common/）
 *
 * 六组件，全量依赖宿主五件套（vue/element-plus/icons/workdesktop-ai 已直引）：
 *  1. LinCrm.badgeType(status)        状态徽标：输入域值→附录 G 枚举色映射（禁止新枚举）
 *  2. LinCrm.fmtMoney(v)              金额格式化：¥ 千分位两位
 *  3. LinCrm.fmtAmount(v)             精度格式化：DECIMAL 两位数字（不带符号）
 *  4. LinCrm.OpTimeline               留痕时间线组件（操作人/时间/内容/类型徽标）
 *  5. LinCrm.DupDialog                查重拦截弹窗组件（命中清单三列 + 三按钮，文案逐字附录 H.2）
 *  6. LinCrm.bus                      联动封装：看板↔列表↔工作台刷新广播
 *
 * 引入方式（页面壳 x-template 场景）：
 *   <script src="/lgg/lin-crm/common/lin-crm-common.js"></script>
 *   app.component('op-timeline', LinCrm.OpTimeline); app.component('dup-dialog', LinCrm.DupDialog);
 */
(function (global) {
  'use strict';

  var LinCrm = { version: '1.0.0' };

  // ------------------------------------------------------------------
  // 0. WD 请求兼容层（本文件必须先于页面脚本加载）
  //
  //    页面统一使用 fetch 风格调用：WD.request(url, { method, data, headers })，
  //    而宿主 workdesktop-ai UMD 仅暴露 window.WorkDesktop.request 的
  //    .get(url+query) / .post(url, body) 对象 API，且从未定义全局 WD。
  //    此处补齐：GET data → query string；POST data → JSON body；
  //    FormData → multipart（删除手工 Content-Type，浏览器自动补 boundary）；
  //    返回解析后的 JSON 信封（{code, data, message}）。
  //  ------------------------------------------------------------------
  (function () {
    if (typeof global.WD !== 'undefined') { return; }
    var WD = function (url, opts) { return WD.request(url, opts); };
    WD.request = function (url, opts) {
      opts = opts || {};
      var method = String(opts.method || 'GET').toUpperCase();
      var headers = Object.assign({}, opts.headers || {});
      var u = url;
      var init = { method: method, headers: headers, credentials: 'same-origin' };
      if (opts.data !== undefined && opts.data !== null) {
        if (typeof FormData !== 'undefined' && opts.data instanceof FormData) {
          delete headers['Content-Type']; // 浏览器按 FormData 自动生成含 boundary 的头
          init.body = opts.data;
        } else if (method === 'GET') {
          var p = new URLSearchParams();
          for (var k in opts.data) {
            if (Object.prototype.hasOwnProperty.call(opts.data, k)
              && opts.data[k] !== '' && opts.data[k] != null
              && typeof opts.data[k] !== 'object') {
              p.append(k, opts.data[k]);
            }
          }
          var qs = p.toString();
          if (qs) { u += (u.indexOf('?') >= 0 ? '&' : '?') + qs; }
        } else {
          if (!headers['Content-Type']) { headers['Content-Type'] = 'application/json'; }
          init.body = JSON.stringify(opts.data);
        }
      }
      return fetch(u, init).then(function (res) { return res.json(); });
    };
    global.WD = WD;
  })();

  // ------------------------------------------------------------------
  // 1. 状态徽标映射（附录 G 7 组全枚举；未知值统一 info 灰，不发明新枚举）
  // ------------------------------------------------------------------
  var BADGE_MAP = {
    // STM-线索
    '待分配': 'warning', '跟进中': 'primary', '已转化': 'success', '无效': 'info',
    // STM-客户
    '有效': 'success', '停用': 'info', '流失': 'danger', '已合并': 'info',
    // STM-商机
    '初步接触': 'info', '需求确认': 'primary', '方案报价': 'warning', '谈判': 'warning',
    '成交': 'success', '输单': 'danger',
    // STM-报价单
    '草稿': 'info', '审批中': 'warning', '已通过': 'primary', '已驳回': 'danger',
    '已报价': 'primary', '客户已确认': 'success',
    // STM-合同
    '待签约': 'warning', '已签约': 'success', '已归档': 'info',
    // STM-工单
    '处理中': 'warning', '已解决': 'success', '已关闭': 'info',
    // STM-待办
    '已完成': 'success', '已超期': 'danger'
  };

  /** 状态→Element Plus tag type；未知值回退 info（不发明新枚举）。 */
  LinCrm.badgeType = function (status) {
    return BADGE_MAP[status] || 'info';
  };

  // ------------------------------------------------------------------
  // 2. 金额格式化：¥ + 千分位 + 两位小数（空/非法返回 '¥0.00'）
  // ------------------------------------------------------------------
  LinCrm.fmtMoney = function (v) {
    var n = Number(v);
    if (!isFinite(n)) { n = 0; }
    var neg = n < 0;
    var s = Math.abs(n).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    return (neg ? '-¥' : '¥') + s;
  };

  // ------------------------------------------------------------------
  // 3. 精度格式化：DECIMAL 两位（不带 ¥，用于表格数值列）
  // ------------------------------------------------------------------
  LinCrm.fmtAmount = function (v) {
    var n = Number(v);
    if (!isFinite(n)) { n = 0; }
    return n.toFixed(2);
  };

  // ------------------------------------------------------------------
  // 6. 联动封装：看板↔列表↔工作台刷新广播（ Headquarters 跨页广播，页面挂载后 on('refresh') ）
  // ------------------------------------------------------------------
  var listeners = {};
  LinCrm.bus = {
    /** 订阅：on('refresh', fn)；返回解绑函数。 */
    on: function (topic, fn) {
      (listeners[topic] = listeners[topic] || []).push(fn);
      return function () {
        var arr = listeners[topic] || [];
        var i = arr.indexOf(fn);
        if (i >= 0) { arr.splice(i, 1); }
      };
    },
    /** 广播：emit('refresh', { scope: 'opportunity' })。 */
    emit: function (topic, payload) {
      (listeners[topic] || []).slice().forEach(function (fn) {
        try { fn(payload || {}); } catch (e) { /* 单订阅者异常不影响其余 */ }
      });
    }
  };

  // ------------------------------------------------------------------
  // 4. 留痕时间线组件（红线"留痕"：操作人/时间/内容/类型徽标）
  //    props.items: [{ operator: '张三', time: '2026-11-16 12:00', content: '...', type: '创建' }]
  //    type 徽标沿用 BADGE_MAP（无命中回退 info）
  // ------------------------------------------------------------------
  LinCrm.OpTimeline = {
    name: 'OpTimeline',
    props: {
      items: { type: Array, default: function () { return []; } },
      emptyText: { type: String, default: '暂无留痕记录' }
    },
    template:
      '<div class="lc-op-timeline">' +
      '  <el-empty v-if="!items.length" :description="emptyText" :image-size="60" />' +
      '  <el-timeline v-else style="padding-left:4px">' +
      '    <el-timeline-item v-for="(it, idx) in items" :key="idx" :timestamp="it.time" placement="top">' +
      '      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">' +
      '        <el-tag size="small" :type="badge(it.type)">{{ it.type || \'操作\' }}</el-tag>' +
      '        <span style="font-weight:600">{{ it.operator }}</span>' +
      '        <span style="color:var(--el-text-color-regular)">{{ it.content }}</span>' +
      '      </div>' +
      '    </el-timeline-item>' +
      '  </el-timeline>' +
      '</div>',
    setup: function () {
      return { badge: LinCrm.badgeType };
    }
  };

  // ------------------------------------------------------------------
  // 5. 查重拦截弹窗组件（FR-LEAD-03 / FR-CUST-01，文案逐字附录 H.2）
  //    v-model:visible；props.hits: [{ name, owner, type }]; emits: view-existing / force-create / cancel
  // ------------------------------------------------------------------
  LinCrm.DupDialog = {
    name: 'DupDialog',
    props: {
      visible: { type: Boolean, default: false },
      hits: { type: Array, default: function () { return []; } },
      /** 允许"仍要创建"按钮（仅管理层权限，false 时隐藏该按钮）。 */
      allowForce: { type: Boolean, default: false }
    },
    emits: ['update:visible', 'view-existing', 'force-create'],
    template:
      '<el-dialog :model-value="visible" title="查重命中提醒" width="560px" @update:model-value="$emit(\'update:visible\', $event)">' +
      '  <el-alert type="warning" :closable="false" show-icon style="margin-bottom:12px" title="已存在相似线索/客户，请先查看避免撞单" />' +
      '  <el-table :data="hits" size="small" border>' +
      '    <el-table-column prop="name" label="名称" min-width="160" />' +
      '    <el-table-column prop="owner" label="负责人" width="110" />' +
      '    <el-table-column prop="type" label="类型" width="90">' +
      '      <template #default="s"><el-tag size="small" type="info">{{ s.row.type }}</el-tag></template>' +
      '    </el-table-column>' +
      '  </el-table>' +
      '  <template #footer>' +
      '    <el-button @click="$emit(\'update:visible\', false)">取消</el-button>' +
      '    <el-button type="primary" plain @click="onView">查看已有</el-button>' +
      '    <el-button v-if="allowForce" type="warning" @click="onForce">仍要创建</el-button>' +
      '  </template>' +
      '</el-dialog>',
    methods: {
      onView: function () { this.$emit('view-existing', this.hits); this.$emit('update:visible', false); },
      onForce: function () { this.$emit('force-create', this.hits); this.$emit('update:visible', false); }
    }
  };

  // ------------------------------------------------------------------
  // 6.1 权限指令 v-perm 工厂（F-08 三语义）：
  //      v-perm="'lin-crm:lead:create'"                    默认语义一：无权限隐藏元素
  //      v-perm="{ code: 'lin-crm:xxx', mode: 'dim' }"    语义二：无权限置灰（disabled + opacity）
  //      v-perm="{ code: 'lin-crm:xxx', mode: 'keep' }"   语义三：仅标记不处理（保留 DOM 供业务自判）
  //    perms 来源：页面 setup 调 WD.request('/lin-crm/support/perms') 后注入。
  // ------------------------------------------------------------------
  LinCrm.makePermDirective = function (permsRef) {
    var has = function (code) {
      var arr = (typeof permsRef === 'function' ? permsRef() : permsRef) || [];
      return arr.indexOf(code) >= 0;
    };
    return {
      mounted: function (el, binding) {
        var val = binding.value;
        var code = typeof val === 'string' ? val : (val && val.code) || '';
        var mode = (typeof val === 'object' && val && val.mode) || 'hide';
        if (!code || has(code)) { return; }
        if (mode === 'hide') {
          el.style.display = 'none';
        } else if (mode === 'dim') {
          el.setAttribute('disabled', 'disabled');
          el.classList.add('is-disabled');
          el.style.opacity = '0.45';
          el.style.pointerEvents = 'none';
        } // mode === 'keep'：仅标记不处理
        el.setAttribute('data-perm-denied', code);
      },
      updated: function () { /* perms 运行期不变更；如需动态刷新由页面重建组件 */ }
    };
  };

  // ------------------------------------------------------------------
  // 6.2 iframe 容器握手（workdesktop 弹层 url 模式的官方 postMessage 协议）
  //
  //    编码指引 §3：详情/子功能用 wd-drawer-button 的 url 模式以 iframe 加载
  //    独立 view，子页与父弹层握手。WdDrawer 内置协议：
  //      子 → 父  wd-container:ready                    握手请求（父收到后回 init）
  //      父 → 子  wd-container:init { data }            透传 :data
  //      子 → 父  wd-container:close                    请求关闭弹层
  //      子 → 父  wd-container:submit-success { ... }   提交成功（父层自动刷 data-grid）
  //      子 → 父  wd-container:dirty { dirty }          脏状态（关闭前二次确认）
  //    ！workdesktop-ai UMD 未导出 useIframeContainer，此处按上述协议做等价封装。
  // ------------------------------------------------------------------
  LinCrm.useIframeContainer = function (options) {
    options = options || {};
    var inFrame = false;
    try { inFrame = global.self !== global.top; } catch (e) { inFrame = true; }
    // 嵌入判定必须显式声明：宿主工作台本身也是以 iframe 承载每个 tab 页面，
    // 仅凭 self !== top 会把普通菜单页误判为弹层子页（tips 消失、出现无效关闭按钮）。
    // 故父弹层的 url 一律追加 embed=1（见各列表页 wd-drawer-button），子页据此启用容器模式。
    var flag = options.embed;
    if (flag === undefined) {
      var v = new URLSearchParams(global.location.search).get('embed');
      flag = (v === '1' || v === 'true');
    }
    var embedded = inFrame && !!flag;
    var origin = global.location.origin;
    var onInit = null;
    var bound = false;

    function send(type, payload) {
      if (!embedded) { return; }
      try { global.parent.postMessage({ type: type, payload: payload }, origin); } catch (e) { /* 跨域/断链忽略 */ }
    }

    var api = {
      /** 当前页是否运行在父容器 iframe 中（决定是否渲染页面级 tips / 返回按钮） */
      embedded: embedded,
      /** 注册握手并主动上报 ready；onInit(data) 收取父层 :data */
      connect: function (handlers) {
        onInit = (handlers && handlers.onInit) || null;
        if (!embedded || bound) { return api; }
        bound = true;
        global.addEventListener('message', function (ev) {
          if (ev.origin !== origin) { return; }
          var m = ev.data;
          if (!m || typeof m !== 'object' || !m.type) { return; }
          if (m.type === 'wd-container:init' && onInit) { onInit((m.payload && m.payload.data) || {}); }
        });
        send('wd-container:ready');
        return api;
      },
      close: function () { send('wd-container:close'); },
      notifySubmitSuccess: function (payload) { send('wd-container:submit-success', payload); },
      setDirty: function (dirty) { send('wd-container:dirty', { dirty: !!dirty }); }
    };
    return api;
  };

  // ------------------------------------------------------------------
  // 6.3 跨页跳转统一入口：宿主工作台的 tab 联动（编码指引 §0.13 / §3）
  //
  //    ！为什么不能用 <wd-route-button> / WD.openStationTab：
  //      · wd-route-button 的跳转语义是 vue-router：先取 $router.push，取不到 router 才兜底
  //        location.href。插件页是独立 Vue 应用、没有 vue-router，于是必然走兜底——在宿主
  //        station 的 iframe 里就是「当前 tab 的内容被整页替换」：tab 标题仍是原页面、左侧菜单
  //        高亮错位、没有新 tab、返回键无历史可退。
  //      · WD.openStationTab / <wd-station-tab-button> 依赖同 realm 的 station 注册表
  //        （registerStation → 按 filter 查实例），iframe 内没有 station 实例，调用返回 0，
  //        按钮点了没反应。
  //      · 宿主 dashboard 显式把 openTab(path, title) 挂到顶层 window（源码注释：供内容区
  //        iframe 直接调用），平台静态库 home-link.js 的 linhubOpenTab 也是同一条桥。
  //        插件页跨页跳转必须走这条桥：开/激活宿主 tab，tab 标题与菜单高亮由图省心接管。
  //
  //    未嵌入工作台（直接访问页面）时退化为整页跳转，入口仍可用。
  // ------------------------------------------------------------------
  function frameOpenTab() {
    // 1) 页面自身带 linhubOpenTab（宿主静态库已引入）
    if (typeof global.linhubOpenTab === 'function') { return global.linhubOpenTab; }
    // 2) 沿帧链向上找宿主注入的 openTab（跨域时立即停止）
    var w = global;
    for (var i = 0; i < 5; i++) {
      try { w = w.parent; } catch (e) { return null; }
      if (!w || w === global) { return null; }
      try { if (typeof w.openTab === 'function') { return w.openTab; } } catch (e) { return null; }
    }
    return null;
  }

  function buildUrl(path, query) {
    var url = path;
    if (query) {
      var p = new URLSearchParams();
      for (var k in query) {
        if (Object.prototype.hasOwnProperty.call(query, k) && query[k] !== '' && query[k] != null) { p.append(k, query[k]); }
      }
      var qs = p.toString();
      if (qs) { url += (url.indexOf('?') >= 0 ? '&' : '?') + qs; }
    }
    return url;
  }

  /**
   * 跳转到工作台内另一个菜单页（跨页跳转的唯一入口）。
   * @param {string} path  目标路由（如 /lin-crm/opportunity/index）
   * @param {string} title tab 标题兜底（菜单反查命中时以菜单标题为准）
   * @param {object} [query] 落地页参数；跨 tab 传递，目标页用 LinCrm.query() 读取
   */
  LinCrm.openTab = function (path, title, query) {
    var url = buildUrl(path, query);
    var opener = frameOpenTab();
    var embedded = false;
    try { embedded = global.self !== global.top; } catch (e) { embedded = true; }
    // 目标 tab 已存在时不会重新加载页面，参数靠 postMessage 补投；
    // 新建 tab 时则由顶层一次性标记兜底（目标页 LinCrm.query() 读取后即清空）
    if (query) {
      try {
        var mark = { path: path, query: query };
        global.top.__lcNavQuery = mark;
        // 目标 tab 已存在时页面不会重载，标记不会被消费；超时自动清掉，避免下次直接打开该页误带参数
        global.setTimeout(function () {
          try { if (global.top.__lcNavQuery === mark) { global.top.__lcNavQuery = null; } } catch (e) { /* ignore */ }
        }, 3000);
      } catch (e) { /* 跨域忽略 */ }
    }
    if (opener && embedded) {
      try { opener(path, title || ''); } catch (e) { global.location.href = url; return; }
      if (query) {
        global.setTimeout(function () {
          try {
            var frames = global.top.document.querySelectorAll('iframe');
            for (var i = 0; i < frames.length; i++) {
              var f = frames[i], w = null, p = '';
              try { w = f.contentWindow; p = w.location.pathname; } catch (e) { w = null; }
              if (!w) { continue; }
              if (p !== path && p.indexOf(path + '/') !== 0) { continue; }
              w.postMessage({ type: 'lc:nav', path: path, query: query }, global.location.origin);
            }
          } catch (e) { /* 跨域或无权限时忽略 */ }
        }, 60);
      }
      return;
    }
    global.location.href = url;
  };

  // 兼容旧调用（历史代码里仍有 LinCrm.go 的用法）
  LinCrm.go = function (path, query) { LinCrm.openTab(path, '', query); };

  // 文件下载（导出 / 导入模板）：必须留在当前帧内发起，响应是 attachment，
  // iframe 不会导航；走 openTab 反而会在工作台开一个「下载」tab。
  LinCrm.download = function (path, query) {
    global.location.href = buildUrl(path, query);
  };

  // ------------------------------------------------------------------
  // 6.3 关联数据选择器取选项（外键一律「选」不「填」）
  //
  //     workdesktop-ai scenarios/06-picker：表单里关联客户/报价单/联系人时，
  //     必须给出可读名称的选择入口，绝不能暴露裸 ID 输入框。统一走本方法：
  //       LinCrm.picker('customer', { keyword: '华为', limit: 20 })
  //       LinCrm.picker('quotation', { customer_id: 16 })
  //       LinCrm.picker('contact', { customer_id: 16 })
  //     返回 Promise<Array<{value, text}>>；接口异常一律resolve空数组，
  //     由页面按空态提示，不抛错打断表单。
  // ------------------------------------------------------------------
  LinCrm.picker = function (type, params) {
    var p = params || {};
    return WD.request('/lin-crm/support/options', {
      data: {
        type: type,
        keyword: p.keyword || '',
        customer_id: p.customer_id || 0,
        ids: p.ids || '',
        limit: p.limit || 20
      }
    }).then(function (r) {
      return (r && r.code >= 0 && r.data && r.data.list) ? r.data.list : [];
    }).catch(function () { return []; });
  };

  // 同一 tab 内已打开页面收到二次跳转参数时，按页注册处理（如「生成合同」再次带单）
  LinCrm.onNav = function (fn) {
    LinCrm.__navHandlers = LinCrm.__navHandlers || [];
    LinCrm.__navHandlers.push(fn);
  };

  (function () {
    if (!global.addEventListener) { return; }
    global.addEventListener('message', function (e) {
      var d = e.data || {};
      if (d.type !== 'lc:nav' || !d.path) { return; }
      if (global.location.pathname !== d.path && global.location.pathname.indexOf(d.path + '/') !== 0) { return; }
      (LinCrm.__navHandlers || []).forEach(function (fn) { try { fn(d.query || {}); } catch (err) { /* 单页异常不拖垮其它 */ } });
    });
  })();

  // ------------------------------------------------------------------
  // 6.4 路由 query 读取（跳转落地页定位用，如 ?quotation_id= / ?id=）
  //
  //    ！workdesktop UMD 未提供 WD.workbench.getQuery，宿主侧也不存在该 API；
  //      页面一律用本方法读地址栏参数，避免各页各写一套且取值为空。
  //      另合并宿主 tab 跳转投递的一次性参数（LinCrm.openTab 的 query）。
  // ------------------------------------------------------------------
  LinCrm.query = function (key) {
    var o = {};
    new URLSearchParams(global.location.search).forEach(function (v, k) { o[k] = v; });
    try {
      var nav = global.top.__lcNavQuery;
      if (nav && nav.path === global.location.pathname && nav.query) {
        for (var k2 in nav.query) {
          if (Object.prototype.hasOwnProperty.call(nav.query, k2)) { o[k2] = nav.query[k2]; }
        }
        global.top.__lcNavQuery = null;
      }
    } catch (e) { /* 跨域或未嵌入时没有标记 */ }
    if (key) { return o[key] != null ? String(o[key]) : ''; }
    return o;
  };

  global.LinCrm = LinCrm;

  // ------------------------------------------------------------------
  // 7. 页面骨架样式（编码指引 §4：wd-panel 作为主内容容器）
  //
  //    各页 .lc-page 为 flex 纵向布局，主内容包在 <wd-panel> 中：
  //    panel 需撑满剩余高度，内部 body/content 链路同高，
  //    使 .lc-grid（表格区）正确填充并可滚动。
  //    选择器用直接子代限定，避免影响页内嵌套的搜索面板。
  //  ------------------------------------------------------------------
  (function () {
    if (global.__lc_panel_css) { return; }
    global.__lc_panel_css = true;
    //  ！wd-panel 的实际层级是 header + content(content-inner(body))，
    //    之前写成 body > content 的层级不成立，导致内容区高度不受约束，
    //    数据一多整块被 content-inner 的 overflow:hidden 裁掉，页面与容器都没有滚动条。
    var css = [
      '.lc-page > .wd-panel{flex:1;min-height:0;display:flex;flex-direction:column}',
      '.lc-page > .wd-panel > .wd-panel__content,',
      '.lc-page > .wd-panel > .wd-panel__content > .wd-panel__content-inner,',
      '.lc-page > .wd-panel > .wd-panel__content > .wd-panel__content-inner > .wd-panel__body{flex:1;min-height:0;display:flex;flex-direction:column}',
      '.lc-page .lc-grid{flex:1;min-height:0;display:flex;flex-direction:column}',
      '.lc-page .lc-grid-body{flex:1;min-height:0}',
      // 内容流页（详情/工作台）由 .lc-page 自身滚动：Chromium 默认是 overlay 滚动条（不悬停就看不见，
      // 用户会当成"没有滚动条"），这里改成常显细条；列表页 .lc-page 不溢出，不会出现滚动条。
      '.lc-page::-webkit-scrollbar{width:10px;height:10px}',
      '.lc-page::-webkit-scrollbar-thumb{background:rgba(144,147,153,.35);border-radius:5px;border:2px solid transparent;background-clip:content-box}',
      '.lc-page::-webkit-scrollbar-thumb:hover{background:rgba(144,147,153,.65);border:2px solid transparent;background-clip:content-box}',
      '.lc-page::-webkit-scrollbar-track,.lc-page::-webkit-scrollbar-corner{background:transparent}'
    ].join('');
    var el = global.document.createElement('style');
    el.setAttribute('data-lc', 'panel-layout');
    el.textContent = css;
    global.document.head.appendChild(el);
  })();
})(window);
