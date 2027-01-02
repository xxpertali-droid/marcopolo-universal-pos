// useSelectableTable
//
// A thin wrapper around useBulkSelection that returns everything a selectable
// table needs, plus the standard header-checkbox props. This is the one-line
// integration point for the common "checkbox column + select all + bulk
// toolbar" pattern:
//
//   const sel = useSelectableTable({ rows, getId })
//   ...
//   <th><SelectionCheckbox {...sel.headerProps} /></th>
//   ...
//   <tr>
//     <td><SelectionCheckbox checked={sel.isSelected(r.id)} onChange={() => sel.toggle(r.id)} /></td>
//     ...
//   </tr>
//   <BulkSelectionToolbar {...sel.toolbarProps} actions={actions} />

import { useMemo } from 'react'
import { useBulkSelection } from './useBulkSelection.js'

export function useSelectableTable({ rows = [], getId, allLabel, someLabel } = {}) {
  const sel = useBulkSelection({ getId })

  const headerProps = useMemo(
    () => ({
      checked: sel.allSelected(rows),
      indeterminate: !sel.allSelected(rows) && sel.someSelected(rows),
      onChange: () =>
        sel.allSelected(rows) ? sel.deselectAll(rows) : sel.selectAll(rows),
      label: allLabel,
    }),
    [rows, sel, allLabel]
  )

  const toolbarProps = useMemo(
    () => ({
      selectedCount: sel.selectedCount,
      onClear: sel.clear,
    }),
    [sel.selectedCount, sel.clear]
  )

  return useMemo(
    () => ({
      ...sel,
      headerProps,
      toolbarProps,
    }),
    [sel, headerProps, toolbarProps]
  )
}

export default useSelectableTable
