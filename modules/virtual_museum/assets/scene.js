import * as THREE from 'three';

export function addFloorRect(scene, rect, y, material, faceDown = false) {
    const width = rect.x1 - rect.x0;
    const length = rect.z1 - rect.z0;
    const mesh = new THREE.Mesh(new THREE.PlaneGeometry(width, length), material);
    mesh.rotation.x = faceDown ? Math.PI / 2 : -Math.PI / 2;
    mesh.position.set((rect.x0 + rect.x1) / 2, y, (rect.z0 + rect.z1) / 2);
    scene.add(mesh);
    return mesh;
}

export function addWallSegment(scene, wall, height, thickness, material) {
    const dx = wall.x2 - wall.x1;
    const dz = wall.z2 - wall.z1;
    const mesh = new THREE.Mesh(new THREE.BoxGeometry(Math.hypot(dx, dz), height, thickness), material);
    mesh.position.set((wall.x1 + wall.x2) / 2, height / 2, (wall.z1 + wall.z2) / 2);
    mesh.rotation.y = -Math.atan2(dz, dx);
    scene.add(mesh);
    return mesh;
}

export function disposeScene(scene, renderer, extraTextures = []) {
    const textures = new Set(extraTextures.filter(Boolean));
    const geometries = new Set();
    const materials = new Set();
    scene.traverse(object => {
        if (object.geometry) geometries.add(object.geometry);
        const list = Array.isArray(object.material) ? object.material : [object.material];
        for (const material of list) {
            if (!material) continue;
            if (material.map) textures.add(material.map);
            materials.add(material);
        }
    });
    for (const texture of textures) texture.dispose();
    for (const material of materials) material.dispose();
    for (const geometry of geometries) geometry.dispose();
    renderer?.dispose?.();
}
