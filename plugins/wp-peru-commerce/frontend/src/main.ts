import { bootstrapApplication } from '@angular/platform-browser';
import { PC_CONFIG, type PcConfig } from './app/config';
import { PcApp } from './app/pc-app';

const root = document.querySelector<HTMLElement>('pc-root[data-pc-root], pc-root[data-api]');
if (root) {
  const scene = root.dataset['scene'];
  const api = root.dataset['api'];
  if (scene && ['cart','checkout','return','admin'].includes(scene) && api) {
    const url = new URL(api, location.href);
    // El renovador de nonce es del núcleo y vive en el mismo origen: si no
    // lo está, se ignora y la pantalla pedirá recargar en lugar de hablar
    // con un tercero.
    let nonceUrl: URL | null = null;
    if (root.dataset['nonceUrl']) {
      try {
        const candidate = new URL(root.dataset['nonceUrl'], location.href);
        if (candidate.origin === location.origin
          && candidate.protocol === 'https:') {
          nonceUrl = candidate;
        }
      } catch { nonceUrl = null; }
    }
    if (url.origin === location.origin && url.protocol === 'https:') {
      const config: PcConfig = {
        scene: scene as PcConfig['scene'],
        apiBase: url.href.endsWith('/') ? url.href : url.href + '/',
        nonce: root.dataset['nonce'] || '',
        nonceUrl: nonceUrl?.href,
        checkoutUrl: root.dataset['checkout'] || undefined,
        digitalOpenUrl: root.dataset['digitalOpenUrl'] || undefined,
        digitalOpenNonce: root.dataset['digitalOpenNonce'] || undefined,
      };
      void bootstrapApplication(PcApp, {
        providers: [
          { provide: PC_CONFIG, useValue: config },
        ],
      }).catch(() => {
        root.textContent = 'No se pudo abrir la interfaz. Vuelve a cargar la página.';
      });
    }
  }
}
