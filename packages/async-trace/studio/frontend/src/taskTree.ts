export function taskTree<T extends { id: number; parent: number | null }>(tasks: T[]) {
  const ids = new Set(tasks.map(task => task.id));
  const children = new Map<number, T[]>();
  const roots: T[] = [];
  for (const task of tasks) {
    if (task.parent === null || !ids.has(task.parent)) {
      roots.push(task);
      continue;
    }
    const siblings = children.get(task.parent);
    if (siblings) siblings.push(task);
    else children.set(task.parent, [task]);
  }

  type Row = { task: T; depth: number; last: boolean };
  const rows: (Row & { hasChildren: boolean })[] = [];
  const seen = new Set<number>();
  function visit(root: T) {
    const pending: Row[] = [{ task: root, depth: 0, last: true }];
    while (pending.length) {
      const row = pending.pop()!;
      if (seen.has(row.task.id)) continue;
      seen.add(row.task.id);
      const branch = children.get(row.task.id) ?? [];
      rows.push({ ...row, hasChildren: branch.length > 0 });
      for (let i = branch.length - 1; i >= 0; i--) {
        pending.push({ task: branch[i], depth: row.depth + 1, last: i === branch.length - 1 });
      }
    }
  }
  for (const root of roots) visit(root);
  // Keep tasks visible even if a malformed recording has a cycle with no root.
  for (const task of tasks) if (!seen.has(task.id)) visit(task);
  return rows;
}

// Hidden nodes pass their children to the nearest visible ancestor.
export function visibleTaskTree<T extends { id: number; parent: number | null }>(
  rows: { task: T; depth: number }[], hidden: ReadonlySet<number>, folded: ReadonlySet<number>,
) {
  const parents: (number | null)[] = [];
  const nodes: { id: number; parent: number | null; task: T }[] = [];
  for (const { task, depth } of rows) {
    const parent = parents[depth - 1] ?? null;
    const visible = !hidden.has(task.id);
    parents[depth] = visible ? task.id : parent;
    if (visible) nodes.push({ id: task.id, parent, task });
  }

  const result = [];
  const continuations = new Set<number>();
  let foldedDepth = Infinity;
  for (const { task: node, depth, last, hasChildren } of taskTree(nodes)) {
    if (depth > foldedDepth) continue;
    foldedDepth = folded.has(node.id) ? depth : Infinity;
    for (const level of continuations) {
      if (level >= depth - 1) continuations.delete(level);
    }
    result.push({ task: node.task, depth, last, hasChildren, guides: [...continuations] });
    if (depth && !last) continuations.add(depth - 1);
  }
  return result;
}
