// useBulkSelection
//
// A reusable multi-select / bulk-selection hook for any list page.
//
// It owns selection state as a Set of record ids, independent of the rows
// currently rendered, so selection survives pagination, filtering, and
// sorting. It exposes the primitives every bulk-action toolbar needs:
//
//   - selectedIds        Set of currently selected record ids (stable)
//   - selectedCount      number of selected ids
//   - isSelected(id)     whether a specific record is selected
//   - toggle(id)         select/deselect one record
//   - select(ids)        add several ids (does not clear existing)
//   - clear()            deselect everything
//   - selectAll(rows)    select every record in the current page/filter set
//   - deselectAll()      clear only the ids in the given list
//   - allSelected(rows)  true when every provided row is selected
//   - someSelected(rows) true when at least one provided row is selected
//
// The hook is deliberately framework-agnostic: it works with any list of
// records that have an `id` (or a custom key via `getId`). It never mutates
// the caller's rows, never assumes an API shape, and never performs requests —
// the page decides what a bulk action does.

import { useCallback, useMemo, useState } from 'react'

export function useBulkSelection({ getId = (row) => row?.id } = {}) {
  const [selectedIds, setSelectedIds] = useState(() => new Set())

  const isSelected = useCallback(
    (id) => selectedIds.has(id),
    [selectedIds]
  )

  const toggle = useCallback((id) => {
    setSelectedIds((prev) => {
      const next = new Set(prev)
      if (next.has(id)) next.delete(id)
      else next.add(id)
      return next
    })
  }, [])

  const select = useCallback((ids) => {
    setSelectedIds((prev) => {
      const next = new Set(prev)
      for (const id of ids) next.add(id)
      return next
    })
  }, [])

  const clear = useCallback(() => {
    setSelectedIds(new Set())
  }, [])

  // Select every record in the current rendered list (respecting the current
  // filter/sort, since the caller passes exactly what is on screen).
  const selectAll = useCallback((rows) => {
    const ids = rows.map(getId).filter((id) => id != null)
    setSelectedIds(new Set(ids))
  }, [getId])

  // Deselect only the records that are currently visible (used by a
  // "Deselect All" that keeps cross-page selection intact).
  const deselectAll = useCallback((rows) => {
    const ids = rows.map(getId).filter((id) => id != null)
    setSelectedIds((prev) => {
      const next = new Set(prev)
      for (const id of ids) next.delete(id)
      return next
    })
  }, [getId])

  // True when every provided row is selected (header checkbox "checked").
  const allSelected = useCallback(
    (rows) => rows.length > 0 && rows.every((r) => selectedIds.has(getId(r))),
    [selectedIds, getId]
  )

  // True when at least one provided row is selected (header indeterminate).
  const someSelected = useCallback(
    (rows) => rows.some((r) => selectedIds.has(getId(r))),
    [selectedIds, getId]
  )

  return useMemo(
    () => ({
      selectedIds,
      selectedCount: selectedIds.size,
      isSelected,
      toggle,
      select,
      clear,
      selectAll,
      deselectAll,
      allSelected,
      someSelected,
    }),
    [selectedIds, isSelected, toggle, select, clear, selectAll, deselectAll, allSelected, someSelected]
  )
}

export default useBulkSelection
