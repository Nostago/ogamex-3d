import * as THREE from '../prototype3d/vendor/three.module.min.js'
import { createPlanetSurface } from '../prototype3d/planetSurface.js'
import { paintSpaceBackdrop } from './spaceBackdrop.js'

// The planet of the game interface as a slowly turning backdrop.
export function createLoginScene(host) {
    paintSpaceBackdrop(host)
    const renderer = new THREE.WebGLRenderer({ antialias: true, alpha: true })
    renderer.setPixelRatio(Math.min(devicePixelRatio, 1.5))
    host.append(renderer.domElement)

    const scene = new THREE.Scene(),
        camera = new THREE.PerspectiveCamera(32, 1, 0.1, 50),
        textures = createPlanetSurface(1024),
        world = new THREE.Group(),
        planet = new THREE.Mesh(
            new THREE.SphereGeometry(1, 96, 64),
            new THREE.MeshStandardMaterial({
                map: textures.surface,
                emissiveMap: textures.cities,
                emissive: 0xffffff,
                emissiveIntensity: 0.28,
                roughness: 0.85,
            }),
        ),
        clouds = new THREE.Mesh(
            new THREE.SphereGeometry(1.012, 96, 64),
            new THREE.MeshStandardMaterial({
                map: textures.clouds,
                transparent: true,
                depthWrite: false,
                roughness: 1,
            }),
        ),
        // Thin rim of light on the edge of the atmosphere.
        glow = new THREE.Mesh(
            new THREE.SphereGeometry(1.07, 96, 64),
            new THREE.ShaderMaterial({
                transparent: true,
                depthWrite: false,
                side: THREE.BackSide,
                blending: THREE.AdditiveBlending,
                vertexShader:
                    'varying vec3 n; varying vec3 v; void main(){ vec4 p = modelViewMatrix * vec4(position, 1.0); n = normalize(normalMatrix * normal); v = normalize(-p.xyz); gl_Position = projectionMatrix * p; }',
                fragmentShader:
                    'varying vec3 n; varying vec3 v; void main(){ float rim = pow(clamp(-dot(n, v) * 2.4, 0.0, 1.0), 2.2); float lit = 0.35 + 0.65 * clamp(dot(n, normalize(vec3(0.98, 0.15, -0.1))) + 0.45, 0.0, 1.0); gl_FragColor = vec4(vec3(0.29, 0.8, 1.0) * lit, rim * 0.75); }',
            }),
        ),
        moon = new THREE.Mesh(
            new THREE.SphereGeometry(0.075, 32, 24),
            new THREE.MeshStandardMaterial({ color: 0x9fb2c0, roughness: 1 }),
        ),
        sun = new THREE.DirectionalLight(0xfff1dc, 3)
    // The night side stays behind the headline and keeps it readable.
    sun.position.set(4, 0.6, -0.4)
    planet.rotation.y = 2.1
    world.rotation.z = 0.32
    world.add(planet, clouds)
    scene.add(world, glow, moon, sun, new THREE.AmbientLight(0x35618a, 0.55))

    const still = matchMedia('(prefers-reduced-motion: reduce)')
    let frame,
        last = 0,
        time = 0
    function draw() {
        clouds.rotation.y = planet.rotation.y + time * 0.012
        moon.position.set(
            Math.cos(time * 0.05 + 0.6) * 1.75,
            0.35 + Math.sin(time * 0.05 + 0.6) * 0.25,
            Math.sin(time * 0.05 + 0.6) * 1.1,
        )
        renderer.render(scene, camera)
    }
    function animate(now) {
        const delta = Math.min(0.1, (now - last) / 1000)
        last = now
        time += delta
        planet.rotation.y += delta * 0.02
        draw()
        frame = requestAnimationFrame(animate)
    }
    function resize() {
        const width = host.clientWidth,
            height = host.clientHeight,
            narrow = width < 900
        if (!width || !height) return
        renderer.setSize(width, height, false)
        camera.aspect = width / height
        // The card covers the right side on wide screens and the top on phones.
        camera.position.z = narrow ? 6.2 : 5.4
        camera.setViewOffset(
            width,
            height,
            narrow ? 0 : width * 0.17,
            narrow ? -height * 0.34 : -height * 0.16,
            width,
            height,
        )
        camera.updateProjectionMatrix()
        draw()
    }
    function motion() {
        cancelAnimationFrame(frame)
        if (still.matches) draw()
        else frame = requestAnimationFrame(animate)
    }
    renderer.domElement.addEventListener('webglcontextlost', () => {
        cancelAnimationFrame(frame)
        host.classList.add('login-scene-static')
    })
    still.addEventListener('change', motion)
    new ResizeObserver(resize).observe(host)
    resize()
    motion()
}
