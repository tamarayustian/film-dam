import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import App from './App';
import { configureApi, type BootstrapData } from './lib/api';
import './styles.css';

interface HmccWindow extends Window {
  HMCC_BOOTSTRAP?: BootstrapData;
}

const container = document.getElementById('hmcc-root');
if (!container) {
  throw new Error('HMCC root element (#hmcc-root) not found');
}

const bootstrap = (window as HmccWindow).HMCC_BOOTSTRAP ?? null;

if (bootstrap) {
  configureApi({
    csrfToken: bootstrap.csrf_token,
    apiBaseUrl: bootstrap.plugin_url,
  });
}

createRoot(container).render(
  <StrictMode>
    <App bootstrap={bootstrap} />
  </StrictMode>,
);
