import { describe, expect, it } from 'vitest';
import { useIdeState } from './useIdeState';

function addTabs(state: ReturnType<typeof useIdeState>, ...paths: string[]) {
  state.openTabs.push(
    ...paths.map((path) => ({
      path,
      filename: path.split('/').pop() || path,
      content: path,
      extension: 'txt',
      isDirty: false,
    })),
  );
}

describe('closing tabs after explorer deletion', () => {
  it('closes the deleted active file and selects another open tab', () => {
    const state = useIdeState();
    addTabs(state, 'src/a.php', 'README.md');
    state.activeTabPath.value = 'src/a.php';

    state.closeDeletedTabs('src/a.php', false);

    expect(state.openTabs.map((tab) => tab.path)).toEqual(['README.md']);
    expect(state.activeTabPath.value).toBe('README.md');
  });

  it('closes folder descendants without matching sibling prefixes', () => {
    const state = useIdeState();
    addTabs(state, 'src/a.php', 'src/nested/b.php', 'src-old/c.php');
    state.activeTabPath.value = 'src/nested/b.php';

    state.closeDeletedTabs('src', true);

    expect(state.openTabs.map((tab) => tab.path)).toEqual(['src-old/c.php']);
    expect(state.activeTabPath.value).toBe('src-old/c.php');
  });

  it('clears the active file and editor state when no tabs remain', () => {
    const state = useIdeState();
    addTabs(state, 'only.php');
    state.activeTabPath.value = 'only.php';

    state.closeDeletedTabs('only.php', false);

    expect(state.openTabs).toHaveLength(0);
    expect(state.activeTabPath.value).toBeNull();
  });

  it('keeps the active tab when a different file is deleted', () => {
    const state = useIdeState();
    addTabs(state, 'active.php', 'other.php');
    state.activeTabPath.value = 'active.php';

    state.closeDeletedTabs('other.php', false);

    expect(state.openTabs.map((tab) => tab.path)).toEqual(['active.php']);
    expect(state.activeTabPath.value).toBe('active.php');
  });
});
