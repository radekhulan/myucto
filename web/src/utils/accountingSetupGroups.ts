import type { SetupProposal, SetupProposalGroup } from '@/api/accountingSetupAssistant'
import { bulkSelection, requiredChartProposalIds } from '@/utils/accountingSetupDependencies'

export interface SetupGroupView {
  group: SetupProposalGroup
  items: SetupProposal[]
  selectableIds: number[]
}

/** Skupiny ze serveru omezené na právě zobrazené návrhy (záložka typu a zdroje). */
export function visibleGroups(
  groups: SetupProposalGroup[],
  visible: SetupProposal[],
  isSelectable: (proposal: SetupProposal) => boolean,
): SetupGroupView[] {
  const byId = new Map(visible.map(proposal => [proposal.id, proposal]))
  return groups
    .map(group => {
      const items = group.proposal_ids.map(id => byId.get(id)).filter((p): p is SetupProposal => p !== undefined)
      return { group, items, selectableIds: items.filter(isSelectable).map(p => p.id) }
    })
    .filter(view => view.items.length > 0)
}

export function groupSelectionState(view: SetupGroupView, selected: Set<number>): 'all' | 'some' | 'none' {
  const chosen = view.selectableIds.filter(id => selected.has(id)).length
  if (chosen === 0) return 'none'
  return chosen === view.selectableIds.length ? 'all' : 'some'
}

/** Zaškrtnutí skupiny: celá vybraná → zrušit, jinak vybrat vše (i s analytikami, na kterých pravidla závisí). */
export function toggleGroupSelection(proposals: SetupProposal[], selected: Set<number>, view: SetupGroupView): Set<number> {
  const selectAll = groupSelectionState(view, selected) !== 'all'
  const scope = view.items.filter(item => view.selectableIds.includes(item.id))
  return bulkSelection(proposals, selected, scope, () => selectAll)
}

/** Výchozí výběr: jen bezpečné nerozhodnuté návrhy a analytiky, které potřebují. */
export function safeSelection(proposals: SetupProposal[], isSelectable: (proposal: SetupProposal) => boolean): Set<number> {
  const next = new Set<number>()
  for (const proposal of proposals) {
    if (proposal.decision !== 'pending' || !proposal.is_safe || !isSelectable(proposal)) continue
    next.add(proposal.id)
    for (const dependencyId of requiredChartProposalIds(proposals, proposal)) next.add(dependencyId)
  }
  return next
}
