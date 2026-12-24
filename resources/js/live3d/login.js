import '../../css/live3d-login.css'

// Both forms are ordinary form posts and remain usable without this script.
const card = document.querySelector('.login-card'),
    tabs = [...document.querySelectorAll('[data-login-tab]')],
    forms = {
        login: document.querySelector('#loginForm'),
        register: document.querySelector('#subscribeForm'),
    }

function show(view, focus = false) {
    for (const [name, form] of Object.entries(forms)) form.hidden = name !== view
    for (const tab of tabs) {
        const selected = tab.dataset.loginTab === view
        tab.setAttribute('aria-selected', String(selected))
        tab.tabIndex = selected ? 0 : -1
        if (selected && focus) tab.focus()
    }
}

for (const tab of tabs) {
    tab.addEventListener('click', () => show(tab.dataset.loginTab))
    tab.addEventListener('keydown', (event) => {
        if (!['ArrowLeft', 'ArrowRight'].includes(event.key)) return
        event.preventDefault()
        show(tab.dataset.loginTab === 'login' ? 'register' : 'login', true)
    })
}
document.querySelector('.login-tabs').hidden = false
show(location.hash === '#register' ? 'register' : card.dataset.loginView)

// Terms, rules and contact are maintained by the administrator on the server.
const dialog = document.querySelector('#login-info'),
    content = document.querySelector('#login-info-content')
document
    .querySelector('#login-info-close')
    .addEventListener('click', () => dialog.close())
for (const link of document.querySelectorAll('[data-login-info]')) {
    link.addEventListener('click', async (event) => {
        if (event.ctrlKey || event.metaKey || event.shiftKey) return
        event.preventDefault()
        try {
            const response = await fetch(link.href, {
                credentials: 'same-origin',
            })
            if (!response.ok) throw new Error('request')
            content.innerHTML = await response.text()
            document.querySelector('#login-info-title').textContent =
                link.textContent.trim()
            dialog.showModal()
        } catch {
            window.open(link.href, '_blank', 'noopener')
        }
    })
}

// Purely decorative: signing in never waits for the planet, nor depends on it.
const scene = document.querySelector('#login-scene')
addEventListener('load', () =>
    import('./loginScene.js')
        .then(({ createLoginScene }) => createLoginScene(scene))
        .catch(() => scene.classList.add('login-scene-static')),
)
