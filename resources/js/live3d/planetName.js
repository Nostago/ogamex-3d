export function initPlanetName({ client, state, refresh, t, setBusy }) {
    const dialog = document.querySelector('#live-rename-dialog'),
        form = document.querySelector('#live-rename-form'),
        name = document.querySelector('#live-rename-name'),
        status = document.querySelector('#live-rename-status'),
        abandon = document.querySelector('#live-abandon'),
        abandonForm = document.querySelector('#live-abandon-form'),
        password = document.querySelector('#live-abandon-password'),
        abandonStatus = document.querySelector('#live-abandon-status')
    let target = null,
        pending = false
    document.querySelector('#live-rename-open').onclick = () => {
        target = { ...state().planet }
        name.value = target.name
        document.querySelector('#live-rename-target').textContent =
            `${target.name} [${target.coordinates}]`
        status.textContent = ''
        abandon.open = false
        abandonForm.reset()
        abandonStatus.textContent = ''
        dialog.showModal()
        name.focus({ preventScroll: true })
        name.select()
    }
    document.querySelector('#live-rename-close').onclick = () => dialog.close()
    form.onsubmit = async (event) => {
        event.preventDefault()
        if (pending || !target || !form.reportValidity()) return
        pending = true
        form.inert = true
        setBusy(true)
        try {
            await client.command(String(target.id), 'rename-planet', {
                newPlanetName: name.value,
            })
            dialog.close()
        } catch (error) {
            status.textContent =
                error.code === 'rejected' ? error.message : t.error_request
        } finally {
            pending = false
            form.inert = false
            setBusy(false)
            await refresh()
        }
    }
    abandonForm.onsubmit = async (event) => {
        event.preventDefault()
        if (
            pending ||
            !target ||
            !abandonForm.reportValidity() ||
            !confirm(
                t.abandon_confirm
                    .replace(':name', () => target.name)
                    .replace(':coordinates', () => target.coordinates),
            )
        )
            return
        pending = true
        abandonForm.inert = true
        setBusy(true)
        try {
            await client.command(String(target.id), 'abandon-planet', {
                password: password.value,
            })
            // Planet list and current planet changed on the server.
            location.reload()
        } catch (error) {
            abandonStatus.textContent =
                error.code === 'rejected' ? error.message : t.error_request
            pending = false
            abandonForm.inert = false
            setBusy(false)
        } finally {
            password.value = ''
        }
    }
    return {
        hide() {
            dialog.close()
            if (!pending) target = null
        },
    }
}
