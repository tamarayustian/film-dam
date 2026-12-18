import { describe, it, expect } from 'vitest';
import { render, screen } from '@testing-library/react';
import App, { buildNavItems } from './App';
import type { BootstrapCapabilities, BootstrapData } from './lib/api';

function bootstrapWith(capabilities: BootstrapCapabilities): BootstrapData {
  return {
    user: { ref: 1, username: 'admin', fullname: 'Admin user' },
    csrf_token: 'csrf-token',
    base_url: 'http://localhost:8082',
    plugin_url: '/plugins/hmcc_workspace',
    capabilities,
    field_ids: {
      person_field: 29,
      action_field: 0,
      view_title_field: 8,
      filename_field: 51,
    },
  };
}

describe('App shell', () => {
  it('renders Library, Review, People, Actions nav items for all capabilities', () => {
    render(
      <App
        bootstrap={bootstrapWith({
          library: true,
          review: true,
          people: true,
          actions: true,
        })}
      />,
    );

    expect(screen.getByText('Library')).toBeInTheDocument();
    expect(screen.getByText('Review')).toBeInTheDocument();
    expect(screen.getByText('People')).toBeInTheDocument();
    expect(screen.getByText('Actions')).toBeInTheDocument();
  });

  it('hides Review for a viewer without hmcc_review', () => {
    render(
      <App
        bootstrap={bootstrapWith({
          library: true,
          review: false,
          people: false,
          actions: false,
        })}
      />,
    );

    expect(screen.getByText('Library')).toBeInTheDocument();
    expect(screen.queryByText('Review')).not.toBeInTheDocument();
  });
});

describe('buildNavItems', () => {
  it('lists all four items when every capability is enabled', () => {
    const items = buildNavItems({
      library: true,
      review: true,
      people: true,
      actions: true,
    });
    expect(items.map((i) => i.label)).toEqual(['Library', 'Review', 'People', 'Actions']);
  });
});
