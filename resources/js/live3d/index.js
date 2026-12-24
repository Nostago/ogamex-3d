import '../../css/prototype3d.css'
import '../../css/live3d.css'
import '../../css/orbital-command.css'
import '../../css/live3d-messages.css'
import '../../css/live3d-command.css'
import '../../css/live3d-ship-grants.css'
import '../../css/live3d-battle-replay.css'
import { createMessageDialogs } from './messageDialogs.js'
import { createSocialUi } from './socialUi.js'
import { createWorkbench } from './workbench.js'
import { createSceneHost } from './sceneHost.js'
import { visualState, modelAliases } from './visualState.js'
import { createLiveClient } from './client.js'
import { formatDuration, renderDuration } from './duration.js'
import { renderEmpire } from './empire.js'
import { renderDashboard } from './dashboard.js'
import { createGalaxy } from './galaxy.js'
import { createQuickFleet } from './quickFleet.js'
import { initReadability } from './readability.js'
import { initPlanetName } from './planetName.js'
import { shipPreviewAssets } from './shipAssets.js'
import { createSystemMap } from './systemMap.js'
import { renderIcons } from './icons.js'
import { createFleetPanel } from './fleetPanel.js'
import { createFleetMonitor } from './fleetMonitor.js'
import { createAdmin } from './admin.js'
import { paintSpaceBackdrop } from './spaceBackdrop.js'
import { skinOriginalArea } from './originalArea.js'
import { createObjectArtwork } from './objectArtwork.js'

const config = JSON.parse(
        document.querySelector('#live-bootstrap').textContent,
    ),
    t = { ...config.t, ...config.operationsT }
initReadability()
const playerMenu = document.querySelector('#live-player-menu')
document.addEventListener('click', (event) => {
    if (!playerMenu.contains(event.target)) playerMenu.open = false
})
playerMenu.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
        playerMenu.open = false
        playerMenu.querySelector('summary').focus()
    }
})
const objectArtwork = createObjectArtwork(t)
const client = createLiveClient({
    ...config,
    token: document.querySelector('meta[name="csrf-token"]').content,
})
const root = document.querySelector('#prototype'),
    status = document.querySelector('#live-status'),
    frame = document.querySelector('#live-original')
const originalPages = [
    'messages',
    'alliance',
    'officers',
    'shop',
    'merchant',
    'notes',
    'buddies',
    'options',
    'highscore',
    'tools',
    'production',
    'facilities',
    'rewards',
    'technology',
    'inventory',
    'market',
    'jumpgate',
    'characterclass',
    'resources',
]
const pages = [
    'planet',
    'empire',
    'buildings',
    'research',
    'ships',
    'fleets',
    'galaxy',
    'defense',
    'alliance',
    'messages',
    'officers',
    'shop',
    'merchant',
    'notes',
    'buddies',
    'options',
    'highscore',
    'tools',
    'production',
    'facilities',
    'rewards',
    'technology',
    'inventory',
    'market',
    'movement',
    'jumpgate',
    'characterclass',
    'resources',
]
if (config.isAdmin) pages.push('admin')
let state = config.initial,
    page = routePage(),
    planet = String(state.planet.id),
    busy = false,
    switching = false,
    planetSwitch = 0,
    scene = null,
    mode = 'map',
    sceneStarted = false,
    rotating = false,
    selected = {},
    group = 'building',
    quantity = '1',
    received = Date.now(),
    renderedScene = '',
    framePage = '',
    framePlanet = '',
    stopped = false
const number = (value) =>
    new Intl.NumberFormat('de-DE', { maximumFractionDigits: 0 }).format(
        typeof value === 'string' && /^\d+$/.test(value)
            ? BigInt(value)
            : Number(value),
    )
const el = (tag, cls, text) => {
    const n = document.createElement(tag)
    if (cls) n.className = cls
    if (text !== undefined) n.textContent = text
    return n
}
const planetName = initPlanetName({
    client,
    state: () => state,
    t,
    setBusy(value) {
        busy = value
        render()
    },
    async refresh() {
        await refresh()
        if (page === 'planet' && mode === 'map') systemMap.show(true)
    },
})
function routePage() {
    const name = location.hash.slice(1)
    return pages.includes(name) ? name : 'planet'
}
function contextUrl(url) {
    const result = new URL(url, location.origin)
    result.searchParams.set('cp', planet)
    result.searchParams.set('ui', 'live3d')
    return result.href
}
function objects() {
    return state.objects.filter((item) =>
        page === 'research'
            ? item.type === 'research'
            : page === 'ships'
              ? item.type === 'ship'
              : page === 'defense'
                ? item.type === 'defense'
                : item.type === group,
    )
}
function show(name, fromFrame = false, fleetTarget) {
    messageDialogs.hide()
    socialUi.hide()
    workbench.hide()
    quickFleet.hide()
    planetName.hide()
    systemMap.hide()
    page = pages.includes(name) ? name : 'planet'
    if (location.hash !== `#${page}`) location.hash = page
    document.querySelectorAll('[data-live-page]').forEach((n) => {
        if (n.dataset.livePage === page) n.setAttribute('aria-current', 'page')
        else n.removeAttribute('aria-current')
    })
    document.querySelector('#live-ui-settings').hidden = page !== 'options'
    root.dataset.page = page
    document.querySelector('#live-heading').textContent = t[page]
    document.querySelector('#live-fleet-stock').hidden = true
    document.querySelector('#live-page-fleets').hidden = ![
        'fleets',
        'movement',
    ].includes(page)
    if (['fleets', 'movement'].includes(page))
        fleetPanel.show(page === 'movement' ? 'movement' : 'plan', fleetTarget)
    else fleetPanel.hide()
    document.querySelector('#live-player-menu').open = false
    document.querySelector('#live-page-empire').hidden = page !== 'empire'
    if (page === 'empire')
        renderEmpire(
            document.querySelector('#live-empire-worlds'),
            state.empire || [],
            { t, el, number, navigate },
        )
    document.querySelector('#live-page-planet').hidden = page !== 'planet'
    document.querySelector('#live-page-catalog').hidden = ![
        'buildings',
        'research',
        'ships',
        'defense',
    ].includes(page)
    document.querySelector('#live-page-admin').hidden = page !== 'admin'
    document.querySelector('#live-page-galaxy').hidden = page !== 'galaxy'
    document.querySelector('#live-page-original').hidden =
        !originalPages.includes(page)
    if (page === 'galaxy') {
        document.querySelector('#live-galaxy-original').href = contextUrl(
            config.links.galaxy,
        )
        galaxy.show()
    }
    if (originalPages.includes(page)) {
        renderAreaTabs(page)
        if (!fromFrame && (framePage !== page || framePlanet !== planet)) {
            framePage = page
            framePlanet = planet
            loadOriginal(config.links[page])
        }
    } else renderCatalog()
    if (page === 'planet' && mode === 'map') systemMap.show()
    if (!fromFrame) window.scrollTo({ top: 0, behavior: 'instant' })
}
function render() {
    if (page === 'empire')
        renderEmpire(
            document.querySelector('#live-empire-worlds'),
            state.empire || [],
            { t, el, number, navigate },
        )
    const selector = document.querySelector('#live-planet')
    selector.replaceChildren()
    for (const item of state.planets) {
        const option = el(
            'option',
            '',
            `${item.name} [${item.coordinates}]${item.type === 3 ? ' · ' + t.moon : ''}`,
        )
        option.value = item.id
        selector.append(option)
    }
    selector.value = planet
    selector.disabled = busy || stopped
    document.querySelector('#live-context').textContent =
        `${state.player} · ${state.planet.name} [${state.planet.coordinates}]`
    const balances = document.querySelector('#live-resources')
    balances.replaceChildren()
    for (const key of ['metal', 'crystal', 'deuterium']) {
        const value = state.resources[key],
            span = el('span', '', `${t[key]} `)
        span.append(el('strong', '', number(value.amount)))
        span.append(
            el(
                'small',
                'live-rate',
                `${value.hour >= 0 ? '+' : ''}${number(value.hour)} / h`,
            ),
        )
        span.title = `${t.storage}: ${number(value.amount)} / ${number(value.limit)}`
        span.classList.add(`resource-${key}`)
        span.dataset.resource = key
        balances.append(span)
    }
    const energy = el('span', 'resource-energy', t.energy)
    energy.append(
        el(
            'strong',
            '',
            `${number(state.energy.made)} / ${number(state.energy.used)}`,
        ),
        el(
            'small',
            'live-rate',
            `${t.energy_factor}: ${number(state.energy.factor)} %`,
        ),
    )
    balances.append(energy)
    const matter = el('button', 'resource-dark-matter', t.dark_matter)
    matter.append(el('strong', '', number(state.darkMatter || 0)))
    matter.addEventListener('click', () => show('shop'))
    balances.append(matter)
    renderDashboard(state, t, el, number, navigate)
    systemMap.contextChanged()
    document.querySelector('#live-production-link').href = contextUrl(
        '/resources/settings',
    )
    document.querySelector('#live-player').textContent = state.player
    document.querySelector('#live-world-name').textContent = state.planet.name
    document.querySelector('#live-world-coordinates').textContent =
        `[${state.planet.coordinates}] · ${state.planet.type === 3 ? t.moon : t.planet}`
    adminPanel?.renderContext()
    renderFleetStock()
    const jump = document.querySelector('[data-nav-action=jumpgate]')
    jump.hidden =
        state.planet.type !== 3 ||
        !state.objects.some(
            (o) => o.key === 'jump_gate' && Number(o.amount) > 0,
        )
    const visual = visualState(state),
        signature = JSON.stringify(visual)
    if (scene && signature !== renderedScene) {
        try {
            scene.update(visual)
            renderedScene = signature
        } catch {
            scene?.dispose()
            scene = null
            status.textContent = t.scene_unavailable
        }
    }
    renderCatalog()
    renderQueues()
    document.querySelector('#live-refresh').disabled = busy || stopped
}
function shipCounts(item) {
    return `${t.op_total}: ${number(item.total ?? item.amount)} · ${t.op_available}: ${number(item.available ?? item.amount)} · ${t.op_on_mission}: ${number(item.onMission ?? '0')}`
}
function renderFleetStock() {
    const stock = document.querySelector('#live-fleet-stock')
    stock.replaceChildren(el('h2', '', t.fleet_stock))
    const grid = el('div', 'fleet-stock-grid')
    for (const item of state.objects.filter(
        (o) => o.type === 'ship' && BigInt(o.total ?? o.amount) > 0n,
    )) {
        const card = el('button', 'fleet-stock-item'),
            image = el('img')
        image.src = modelAliases[item.key]
            ? `/img/live3d/models/${modelAliases[item.key]}.webp`
            : item.image
        image.alt = ''
        card.append(
            image,
            el('span', '', item.name),
            el('strong', '', shipCounts(item)),
        )
        card.addEventListener('click', () => navigate('ships', null, item.id))
        grid.append(card)
    }
    stock.append(grid.childElementCount ? grid : el('p', 'muted', t.no_ships))
}
function renderCatalog() {
    const focus = document.activeElement?.id === 'live-quantity'
    const scroll = document.querySelector('#live-catalog').scrollTop
    const list = document.querySelector('#live-catalog'),
        detail = document.querySelector('#live-detail'),
        groups = document.querySelector('#live-groups')
    groups.replaceChildren()
    if (!['buildings', 'research', 'ships', 'defense'].includes(page)) return
    if (page === 'buildings')
        for (const kind of ['building', 'station', 'defense']) {
            const button = el('button', '', t[kind])
            button.setAttribute('aria-pressed', String(group === kind))
            button.addEventListener('click', () => {
                group = kind
                renderCatalog()
            })
            groups.append(button)
        }
    const rows = objects()
    list.replaceChildren()
    if (!rows.some((o) => o.id === selected[page])) selected[page] = rows[0]?.id
    for (const item of rows) {
        const button = el('button', 'live-object')
        button.dataset.object = item.key
        button.setAttribute('aria-pressed', String(item.id === selected[page]))
        if (item.image) {
            const image = el(
                'img',
                item.type === 'ship' || modelAliases[item.key]
                    ? 'object-thumbnail model-thumbnail'
                    : 'object-thumbnail',
            )
            image.src = modelAliases[item.key]
                ? `/img/live3d/models/${modelAliases[item.key]}.webp`
                : item.image
            image.alt = ''
            image.loading = 'lazy'
            button.append(image)
        }
        const text = el('span', 'object-text')
        text.append(
            el('strong', '', item.name),
            el(
                'small',
                '',
                item.type === 'ship'
                    ? shipCounts(item)
                    : `${item.type === 'defense' ? t.ready : t.level}: ${number(item.amount)}`,
            ),
        )
        const pending =
            item.type === 'ship' || item.type === 'defense'
                ? state.queues.unit
                      .filter((q) => q.objectId === item.id)
                      .reduce((total, q) => total + BigInt(q.quantity), 0n)
                : 0n
        if (pending > 0n)
            text.append(
                el(
                    'small',
                    'production-count',
                    `${number(String(pending))} ${t.in_production}`,
                ),
            )
        button.append(text, el('span', 'object-chevron', '›'))
        button.addEventListener('click', () => {
            selected[page] = item.id
            quantity = '1'
            renderCatalog()
            if (innerWidth < 850) detail.scrollIntoView({ block: 'start' })
        })
        list.append(button)
    }
    const item = rows.find((o) => o.id === selected[page])
    detail.replaceChildren()
    if (!item) {
        detail.append(el('p', '', t.empty))
        return
    }
    const activeJob = [
        ...state.queues.building,
        ...state.queues.unit.slice(0, 1),
    ].find((job) => job.objectId === item.id && job.active !== false)
    detail.append(
        objectArtwork.set(
            item,
            activeJob
                ? {
                      ...activeJob,
                      seconds: activeJob.unitSeconds || activeJob.seconds,
                      remaining: Math.max(
                          0,
                          (activeJob.nextRemaining ?? activeJob.remaining) -
                              (Date.now() - received) / 1000,
                      ),
                  }
                : null,
        ),
    )
    if (
        item.type === 'ship' &&
        !activeJob &&
        state.queues.unit.some((job) => job.objectId === item.id)
    )
        detail.append(el('p', 'unit-waiting-hint', t.unit_waiting_hint))
    detail.append(
        el('h2', '', item.name),
        el('p', '', item.description),
        el(
            'p',
            '',
            item.type === 'ship'
                ? shipCounts(item)
                : `${item.type === 'defense' ? t.ready : t.level}: ${number(item.amount)}`,
        ),
    )
    const technical = el('button', '', t.technology)
    technical.addEventListener('click', () => {
        show('technology')
        loadOriginal(`/play-3d/technology?object_id=${item.id}&tab=2`)
    })
    detail.append(technical)
    if (
        ['jump_gate', 'missile_silo', 'alliance_depot', 'space_dock'].includes(
            item.key,
        )
    ) {
        const action = el('button', '', t.facility_actions)
        action.addEventListener('click', () => show('facilities'))
        detail.append(action)
    } else if (
        ['building', 'station'].includes(item.type) &&
        Number(item.amount) > 0
    ) {
        const action = el('button', '', t.demolish_actions)
        action.addEventListener('click', () =>
            show(item.type === 'building' ? 'resources' : 'facilities'),
        )
        detail.append(action)
    }
    detail.append(el('h3', '', t.single_cost))
    const costs = el('div', 'cost-grid')
    for (const [key, value] of Object.entries(item.cost)) {
        if (!value) continue
        const row = el('div', `cost-item resource-${key}`, t[key])
        row.append(el('strong', '', number(value)))
        costs.append(row)
    }
    detail.append(
        costs,
        el('p', '', `${t.duration}: ${formatDuration(item.seconds, t)}`),
    )
    const unit = ['ship', 'defense'].includes(item.type)
    if (item.requirements.length) {
        const requirements = el('section', 'requirements-panel')
        requirements.append(el('h3', '', t.op_requirements))
        for (const requirement of item.requirements) {
            const row = el(
                'p',
                `requirement ${requirement.met ? 'requirement-met' : 'requirement-missing'}`,
            )
            row.dataset.requirement = requirement.key
            row.append(
                el(
                    'strong',
                    '',
                    `${requirement.met ? '✓' : '✕'} ${requirement.name}: ${requirement.met ? t.op_met : t.op_missing}`,
                ),
                el(
                    'span',
                    '',
                    `${t.op_current}: ${requirement.current} / ${t.op_required}: ${requirement.level}`,
                ),
            )
            requirements.append(row)
        }
        detail.append(requirements)
    }
    const reason = state.vacation
        ? t.vacation
        : !item.requirementsMet
          ? t.missing_requirements
          : !item.affordable
            ? t.missing_resources
            : null
    if (reason) detail.append(el('p', '', reason))
    const start = el('button', '', unit ? t.produce : t.start)
    start.id = 'live-start'
    start.disabled = busy || stopped || !!reason
    if (unit) {
        const label = el(
                'label',
                '',
                `${t.quantity} · ${t.available_budget}: ${number(item.maxAmount)}`,
            ),
            input = el('input')
        input.id = 'live-quantity'
        input.type = 'number'
        input.min = 1
        input.step = 1
        input.value = quantity
        const validate = () => {
            start.disabled =
                busy ||
                stopped ||
                !!reason ||
                !/^\d+$/.test(quantity) ||
                BigInt(quantity) < 1n ||
                BigInt(quantity) > BigInt(item.maxAmount)
        }
        input.addEventListener('input', () => {
            quantity = input.value
            validate()
        })
        label.append(input)
        detail.append(label)
        const presets = el('div', 'quantity-presets')
        for (const value of ['1', '10', '100', String(item.maxAmount)]) {
            const preset = el(
                'button',
                '',
                value === String(item.maxAmount) ? t.max : value,
            )
            preset.disabled =
                busy ||
                stopped ||
                BigInt(value) < 1n ||
                BigInt(value) > BigInt(item.maxAmount)
            preset.addEventListener('click', () => {
                quantity = value
                input.value = value
                validate()
            })
            presets.append(preset)
        }
        detail.append(presets)
        validate()
    }
    const action =
        item.type === 'research' ? 'research' : unit ? item.type : 'build'
    start.addEventListener('click', () =>
        command(action, {
            technologyId: item.id,
            ...(unit ? { amount: quantity } : {}),
        }),
    )
    detail.append(start)
    const note = el('p', '', t.server_checks)
    detail.append(note)
    list.scrollTop = scroll
    if (focus)
        document.querySelector('#live-quantity')?.focus({ preventScroll: true })
}
function renderQueues() {
    const host = document.querySelector('#live-queues')
    host.replaceChildren()
    for (const [kind, items] of Object.entries(state.queues)) {
        if (!items.length) continue
        const card = el('section', 'card')
        card.append(el('h2', '', t[`queue_${kind}`]))
        for (const item of items) {
            const row = el('p', 'live-queue')
            row.dataset.queue = kind
            row.append(
                el('strong', '', item.name),
                el(
                    'span',
                    '',
                    item.quantity
                        ? `${t.remaining}: ${number(item.quantity)}`
                        : `${t.target}: ${item.target}`,
                ),
            )
            const time = el('span')
            if (kind === 'unit') {
                const badge = el(
                    'strong',
                    'unit-queue-state',
                    item.active ? t.unit_active : t.unit_waiting,
                )
                badge.dataset.unitQueueActive = String(item.active)
                row.append(badge)
            }
            time.dataset.remaining =
                item.active === false ? item.seconds : item.remaining
            time.dataset.active = String(item.active)
            row.append(time)
            if (kind !== 'unit') {
                const cancel = el('button', '', t.cancel)
                cancel.disabled = busy || stopped
                cancel.addEventListener('click', () => {
                    if (confirm(t.cancel_confirm))
                        command(`cancel-${kind}`, {
                            technologyId: item.objectId,
                            listId: item.id,
                        })
                })
                row.append(cancel)
            }
            card.append(row)
        }
        host.append(card)
    }
    updateCountdowns()
}
function updateCountdowns() {
    for (const node of document.querySelectorAll('[data-progress-remaining]')) {
        if (node.dataset.active === 'true')
            node.value = Math.min(
                node.max,
                Math.max(
                    0,
                    Number(node.dataset.total) -
                        Number(node.dataset.progressRemaining) +
                        (Date.now() - received) / 1000,
                ),
            )
    }
    for (const node of document.querySelectorAll('[data-remaining]')) {
        const left = Math.max(
            0,
            Number(node.dataset.remaining) -
                Math.floor((Date.now() - received) / 1000),
        )
        let clock = node.querySelector('.order-countdown-clock')
        if (!clock) {
            const caption = el('span', 'order-countdown-status')
            clock = el('span', 'order-countdown-clock')
            node.classList.add('order-countdown')
            node.replaceChildren(caption, clock)
        }
        const active = node.dataset.active === 'true',
            remaining = active
                ? left
                : Math.max(0, Number(node.dataset.remaining)),
            caption = node.querySelector('.order-countdown-status'),
            label = active
                ? remaining > 0
                    ? ''
                    : t.processing
                : remaining > 0
                  ? t.queued
                  : `${t.queued} · ${t.op_duration_on_start}`
        if (caption.textContent !== label) caption.textContent = label
        caption.hidden = !label
        clock.hidden = remaining <= 0
        if (remaining > 0) renderDuration(clock, remaining, t)
    }
}
function failure(error) {
    status.textContent =
        error.code === 'rejected'
            ? error.message
            : t[`error_${error.code}`] || t.error_request
    if (error.code === 'session') {
        stopped = true
        document.querySelector('#live-login').hidden = false
        document
            .querySelectorAll('#live-detail button,#live-queues button')
            .forEach((n) => (n.disabled = true))
    }
}
async function refresh() {
    if (busy || stopped || switching) return
    try {
        const next = await client.load(planet)
        if (next) {
            state = next
            received = Date.now()
            render()
        }
    } catch (error) {
        failure(error)
    }
}
async function command(action, payload) {
    if (busy || stopped) return
    busy = true
    render()
    try {
        await client.command(planet, action, payload)
        status.textContent = t.accepted
    } catch (error) {
        failure(error)
    } finally {
        busy = false
        await refresh()
        render()
    }
}
async function switchPlanet(id) {
    if (busy || stopped) return
    planetName.hide()
    const previous = String(state.planet.id),
        version = ++planetSwitch
    switching = true
    if (['fleets', 'movement'].includes(page)) fleetPanel.hide()
    systemMap.hide()
    planet = String(id)
    try {
        const next = await client.load(planet)
        if (next && version === planetSwitch) {
            state = next
            received = Date.now()
            render()
            show(page)
        }
    } catch (error) {
        if (version !== planetSwitch) return
        planet = previous
        failure(error)
        render()
        show(page)
    } finally {
        if (version === planetSwitch) switching = false
    }
}

let originalTimer, originalPendingUrl
function originalLoading() {
    frame.dataset.ready = 'false'
    const loader = document.querySelector('#live-original-loader')
    loader.hidden = false
    loader.setAttribute('aria-busy', 'true')
    document.querySelector('#live-original-loading-text').textContent =
        t.loading
    document.querySelector('#live-original-retry').hidden = true
    clearTimeout(originalTimer)
    originalTimer = setTimeout(() => {
        loader.removeAttribute('aria-busy')
        document.querySelector('#live-original-loading-text').textContent =
            t.error_request
        document.querySelector('#live-original-retry').hidden = false
    }, 20000)
}
function loadOriginal(url) {
    framePage = page
    framePlanet = planet
    originalLoading()
    originalPendingUrl = contextUrl(url)
    frame.src = originalPendingUrl
}
document
    .querySelector('#live-original-retry')
    .addEventListener('click', () =>
        loadOriginal(originalPendingUrl || config.links[page]),
    )
frame.addEventListener('load', () => {
    try {
        const doc = frame.contentDocument
        if (!doc) return
        const url = new URL(frame.contentWindow.location.href)
        if (url.href === 'about:blank') return
        if (url.pathname.startsWith('/login')) {
            failure({ code: 'session' })
            return
        }
        if (
            originalPendingUrl &&
            url.pathname.split('/')[1] !==
                new URL(originalPendingUrl).pathname.split('/')[1]
        )
            return
        originalPendingUrl = null
        const style = doc.createElement('style')
        style.textContent =
            'body{background:#07121f!important;min-width:0!important;color:#bcd3e4}#siteHeader,#siteFooter,#headerbarcomponent,#resourcesbarcomponent,#left,#right,#pageReloader{display:none!important}#pageContent{width:100%!important;min-width:0!important;margin:0!important;padding:0!important}#middle{width:100%!important;min-width:0!important;float:none!important;margin:0!important;padding:0!important}#inhalt{margin:0 auto!important}'
        doc.head.append(style)
        skinOriginalArea(frame, {
            t,
            planet,
            refresh,
            openFleet,
            onLoading: originalLoading,
            messages: messageDialogs,
            social: socialUi,
            workbench,
        })
        clearTimeout(originalTimer)
        frame.dataset.ready = 'true'
        frame.ownerDocument.querySelector('#live-original-loader').hidden = true
        // A late load from a hidden original view must not undo navigation or
        // a planet selection in the surrounding interface.
        if (!originalPages.includes(page) || framePlanet !== planet) return
        const cp = url.searchParams.get('cp')
        if (cp && cp !== planet) {
            loadOriginal(config.links[page])
            return
        }
        // The frame only shows single areas, never a complete interface.
        if (['/overview', '/play-3d'].includes(url.pathname)) {
            framePage = ''
            show('planet')
            return
        }
        const area = url.pathname.startsWith('/fleet')
            ? 'fleets'
            : url.pathname.startsWith('/galaxy')
              ? 'galaxy'
              : url.pathname.startsWith('/messages')
                ? 'messages'
                : url.pathname.startsWith('/alliance')
                  ? 'alliance'
                  : url.pathname.startsWith('/highscore')
                    ? 'highscore'
                    : url.pathname.startsWith('/buddies')
                      ? 'buddies'
                      : url.pathname.startsWith('/merchant')
                        ? 'merchant'
                        : url.pathname.includes('/notes')
                          ? 'notes'
                          : url.pathname.startsWith('/premium')
                            ? 'officers'
                            : null
        if (area === 'fleets') {
            openFleet(url.href)
            return
        }
        if (area === 'galaxy') {
            show('galaxy')
            return
        }
        if (area && area !== page) {
            framePage = area
            show(area, true)
        }
    } catch {
        clearTimeout(originalTimer)
        frame.dataset.ready = 'false'
        document.querySelector('#live-original-loader').hidden = false
        document.querySelector('#live-original-loading-text').textContent =
            t.error_request
        document.querySelector('#live-original-retry').hidden = false
        status.textContent = t.frame_fallback
    }
})
document.querySelectorAll('[data-live-page]').forEach((link) =>
    link.addEventListener('click', (event) => {
        event.preventDefault()
        show(link.dataset.livePage)
    }),
)
window.addEventListener('hashchange', () => {
    const target = routePage()
    if (target !== page) show(target)
})
document
    .querySelector('#live-planet')
    .addEventListener('change', (e) => switchPlanet(e.target.value))
document.querySelector('#live-refresh').addEventListener('click', () => {
    refresh()
    if (page === 'galaxy') galaxy.show(true)
    if (page === 'planet' && mode === 'map') systemMap.show(true)
})
function setMode(next) {
    mode = next
    root.dataset.mode = mode
    document.querySelector('#live-system-map').hidden = mode !== 'map'
    document.querySelector('.scene-panel').hidden = mode === 'map'
    if (mode === 'map') {
        if (page === 'planet') systemMap.show()
    } else {
        systemMap.hide()
        scene?.setMode(mode)
        if (scene && !sceneStarted) {
            sceneStarted = true
            scene.start()
        }
    }
    document
        .querySelector('#live-system-map-mode')
        .setAttribute('aria-pressed', String(mode === 'map'))
    document
        .querySelector('#live-overview-mode')
        .setAttribute('aria-pressed', String(mode === 'overview'))
    document
        .querySelector('#live-colony')
        .setAttribute('aria-pressed', String(mode === 'colony'))
    document
        .querySelector('#live-orbit')
        .setAttribute('aria-pressed', String(mode === 'orbit'))
}
document
    .querySelector('#live-system-map-mode')
    .addEventListener('click', () => setMode('map'))
document
    .querySelector('#live-overview-mode')
    .addEventListener('click', () => setMode('overview'))
document
    .querySelector('#live-colony')
    .addEventListener('click', () => setMode('colony'))
document
    .querySelector('#live-orbit')
    .addEventListener('click', () => setMode('orbit'))
document
    .querySelector('#live-zoom-in')
    .addEventListener('click', () => scene?.zoom(-2))
document
    .querySelector('#live-zoom-out')
    .addEventListener('click', () => scene?.zoom(2))
document
    .querySelector('#live-camera')
    .addEventListener('click', () => scene?.resetCamera())
document.querySelector('#live-rotate').addEventListener('click', (e) => {
    rotating = !rotating
    scene?.setRotation(rotating)
    e.currentTarget.setAttribute('aria-pressed', String(rotating))
})
async function navigate(target, category, id, world) {
    if (world && String(world) !== planet) {
        await switchPlanet(world)
        if (String(world) !== planet) return
    }
    if (category && ['building', 'station', 'defense'].includes(category))
        group = category
    if (id) selected[target] = id
    show(target)
}
const galaxy = createGalaxy({
    url: config.galaxyUrl,
    t,
    el,
    number,
    context: () => state.planet,
    onError: failure,
    openArea(url, area = 'tools') {
        show(area)
        loadOriginal(url)
    },
    openFleet: (value) =>
        quickFleet.open(value, { advanced: () => openFleet(value) }),
    config,
    refresh,
})
const adminPanel = config.isAdmin
    ? createAdmin({
          config,
          t,
          el,
          number,
          state: () => state,
          setBusy(value) {
              busy = value
              render()
          },
          refresh,
      })
    : null
const fleetPanel = createFleetPanel({
    config: {
        ...config,
        token: document.querySelector('meta[name="csrf-token"]').content,
    },
    t,
    el,
    number,
    state: () => state,
    refresh,
    onError: failure,
})
const quickFleet = createQuickFleet({
    config,
    t,
    el,
    number,
    state: () => state,
    refresh,
    onError: failure,
    onSent: () => {
        status.textContent = t.op_sent
        systemMap.refreshRadar()
    },
})
const messageDialogs = createMessageDialogs({
    t: config.messageT,
    replayT: config.replayT,
    refresh,
    planet: () => planet,
    objects: () => state.objects,
    openGalaxy: (url) => {
        show('galaxy')
        galaxy.goTo(
            url.searchParams.get('galaxy'),
            url.searchParams.get('system'),
        )
    },
    openFleet: (value) =>
        quickFleet.open(value, { advanced: () => openFleet(value) }),
})
const socialUi = createSocialUi({
    t: config.socialT,
    planet: () => planet,
    refresh,
    openGalaxy: (url) => {
        show('galaxy')
        galaxy.goTo(
            url.searchParams.get('galaxy'),
            url.searchParams.get('system'),
        )
    },
})
const workbench = createWorkbench({
    t: config.workT,
    resourceNames: config.t,
    planet: () => planet,
    refresh,
})
const systemMap = createSystemMap({
    config,
    t,
    el,
    state: () => state,
    actions: galaxy,
    switchPlanet,
    fleetPanel,
    quickFleet,
    number,
    openFleet,
    onError: failure,
})
function openFleet(value) {
    const url = new URL(value, location.origin)
    const target = Object.fromEntries(url.searchParams)
    show(
        url.pathname.includes('movement') ? 'movement' : 'fleets',
        false,
        target,
    )
}
renderIcons()
paintSpaceBackdrop(document.querySelector('.orbital-stage'))
const fleetMonitor = createFleetMonitor({
    url: config.fleetEventsUrl,
    t,
    el,
    number,
    navigate,
    onSession: () => failure({ code: 'session' }),
})
render()
show(page)
const names = { ...config.models }
for (const object of state.objects)
    if (modelAliases[object.key]) names[modelAliases[object.key]] = object.name
scene = createSceneHost({
    host: document.querySelector('#scene'),
    labels: document.querySelector('#scene-labels'),
    names,
    t,
    onStatus: (text) => (status.textContent = text),
    select(id) {
        const object = state.objects.find(
            (o) => String(o.id) === String(id).replace(/^ship-/, ''),
        )
        if (!object) return
        if (object.type === 'ship') {
            selected.ships = object.id
            show('ships')
        } else if (object.type === 'defense') {
            selected.defense = object.id
            show('defense')
        } else {
            group = object.type
            selected.buildings = object.id
            show('buildings')
        }
    },
})
scene.update(visualState(state))
renderedScene = JSON.stringify(visualState(state))
setMode(mode)
root.dataset.ready = 'true'
const poll = setInterval(() => {
        if (document.hidden) return
        if (
            Object.values(state.queues).some((items) => items.length) ||
            Date.now() - received >= 15000
        )
            refresh()
    }, 5000),
    clock = setInterval(updateCountdowns, 1000)
window.addEventListener('pagehide', (event) => {
    // Safari restores bfcache pages without rerunning this module. Keep the
    // paused scene alive so returning from the original interface still works.
    if (event.persisted) return
    clearInterval(poll)
    clearInterval(clock)
    clearTimeout(originalTimer)
    quickFleet.dispose()
    messageDialogs.dispose()
    socialUi.dispose()
    workbench.dispose()
    systemMap.dispose()
    adminPanel?.dispose()
    galaxy.dispose()
    fleetMonitor.dispose()
    fleetPanel.dispose()
    client.dispose()
    scene?.dispose()
    objectArtwork.dispose()
})
window.addEventListener('pageshow', (event) => {
    if (event.persisted) refresh()
})
document.addEventListener('visibilitychange', () => {
    if (!document.hidden) refresh()
})

document.querySelectorAll('[data-nav-action]').forEach((link) =>
    link.addEventListener('click', (event) => {
        event.preventDefault()
        show(link.dataset.navAction)
    }),
)
document
    .querySelector('#live-galaxy-original')
    .addEventListener('click', (event) => {
        event.preventDefault()
        galaxy.show(true)
    })

function renderAreaTabs(area) {
    const hint = document.querySelector('#live-original-capability')
    hint.hidden = true
    const host = document.querySelector('#live-area-tabs')
    host.replaceChildren()
    const links =
        area === 'messages'
            ? [
                  [t.messages, '/messages'],
                  [t.chat, '/chat'],
              ]
            : area === 'fleets'
              ? [
                    [t.fleet_dispatch, '/fleet'],
                    [t.fleet_movements, '/fleet/movement'],
                ]
              : []
    for (const [label, url] of links) {
        const button = el('button', '', label)
        button.addEventListener('click', () => {
            loadOriginal(url)
        })
        host.append(button)
    }
}

document
    .querySelector('#live-production-link')
    .addEventListener('click', (event) => {
        event.preventDefault()
        show('production')
    })
