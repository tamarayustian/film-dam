import { useMemo } from 'react';
import type { BootstrapCapabilities, BootstrapData } from './lib/api';

export interface NavItem {
  id: string;
  label: string;
}

export function buildNavItems(capabilities: BootstrapCapabilities): NavItem[] {
  const items: NavItem[] = [{ id: 'library', label: 'Library' }];
  if (capabilities.review) {
    items.push({ id: 'review', label: 'Review' });
  }
  if (capabilities.people) {
    items.push({ id: 'people', label: 'People' });
  }
  if (capabilities.actions) {
    items.push({ id: 'actions', label: 'Actions' });
  }
  return items;
}

interface AppProps {
  bootstrap?: BootstrapData | null;
}

export default function App({ bootstrap = null }: AppProps) {
  const capabilities: BootstrapCapabilities = bootstrap?.capabilities ?? {
    library: false,
    review: false,
    people: false,
    actions: false,
  };
  const navItems = useMemo(() => buildNavItems(capabilities), [capabilities]);
  const user = bootstrap?.user;

  return (
    <div className="hmcc-shell">
      <header className="hmcc-header">
        <span className="hmcc-brand">HMCC Workspace</span>
        {user ? (
          <span className="hmcc-user">{user.fullname || user.username}</span>
        ) : null}
      </header>
      <nav className="hmcc-nav" aria-label="Primary">
        {navItems.map((item) => (
          <a key={item.id} className="hmcc-nav-item" href={`#${item.id}`}>
            {item.label}
          </a>
        ))}
      </nav>
      <main className="hmcc-main">
        <p className="hmcc-placeholder">Select a workspace.</p>
      </main>
    </div>
  );
}
