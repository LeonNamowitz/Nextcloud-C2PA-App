/**
 * SPDX-FileCopyrightText: 2026 Leon Namowitz
 * SPDX-License-Identifier: MIT
 */

import type { IFileAction, INode } from '@nextcloud/files'

import { getCurrentUser } from '@nextcloud/auth'
import { getSidebar, Permission, registerFileAction } from '@nextcloud/files'
import { registerDavProperty } from '@nextcloud/files/dav'
import { t } from '@nextcloud/l10n'
import { APP_ID, isSupported, nodeState, nodeSummary } from './api.ts'
import { defineSidebarTab, TAG_NAME } from './sidebarTab.ts'
import { CertificateIcon, h, icon, injectStyle, stateInfo } from './ui.ts'

const TAB_ID = APP_ID

// File metadata written by the server-side scanner, delivered with every PROPFIND
registerDavProperty('nc:metadata-c2pa-state')
registerDavProperty('nc:metadata-c2pa-summary')

injectStyle()

function canOpenSidebar(node: INode): boolean {
	return getCurrentUser() !== null && (node.permissions & Permission.READ) !== 0 && getSidebar().available
}

function badgeTitle(node: INode): string {
	const info = stateInfo(nodeState(node))
	const summary = nodeSummary(node)
	const parts = [info.title]
	if (summary?.issuer) {
		parts.push(t(APP_ID, 'Signed by {issuer}', { issuer: summary.issuer }))
	}
	if (summary?.generator) {
		parts.push(t(APP_ID, 'Made with {generator}', { generator: summary.generator }))
	}
	if (summary?.ai) {
		parts.push(t(APP_ID, 'Declares AI-generated content'))
	}
	if (summary?.fetched) {
		parts.push(t(APP_ID, 'Checked with a fetched remote manifest'))
	}
	return parts.join('\n')
}

const badgeAction: IFileAction = {
	id: `${APP_ID}-badge`,
	displayName: () => t(APP_ID, 'Content Credentials'),
	iconSvgInline: () => CertificateIcon,
	order: -50,

	enabled({ nodes }) {
		return nodes.length === 1 && stateInfo(nodeState(nodes[0]!)).badge !== ''
	},

	async exec({ nodes }) {
		const node = nodes[0]
		if (canOpenSidebar(node)) {
			getSidebar().open(node, TAB_ID)
		}
		return null
	},

	async renderInline({ nodes }) {
		const node = nodes[0]
		const info = stateInfo(nodeState(node))
		if (info.badge === '') {
			return null
		}
		const summary = nodeSummary(node)
		const title = badgeTitle(node)
		const open = (event: Event) => {
			event.stopPropagation()
			event.preventDefault()
			if (canOpenSidebar(node)) {
				getSidebar().open(node, TAB_ID)
			}
		}
		// a span, not a <button>: the global Nextcloud button styles would override the tone colors
		return h('span', {
			role: 'button',
			tabindex: '0',
			class: `cc-badge cc-tone-${info.tone}`,
			title,
			'aria-label': title,
			onclick: open,
			onkeydown: (event: Event) => {
				const key = (event as KeyboardEvent).key
				if (key === 'Enter' || key === ' ') {
					open(event)
				}
			},
		}, icon(info.icon, 16), info.badge, summary?.ai ? h('span', { class: 'cc-ai' }, t(APP_ID, 'AI')) : null)
	},
}

registerFileAction(badgeAction)

getSidebar().registerTab({
	id: TAB_ID,
	// short label: sidebar tab names are truncated at ~12 characters
	displayName: t(APP_ID, 'Credentials'),
	iconSvgInline: CertificateIcon,
	order: 90,
	tagName: TAG_NAME,
	enabled: ({ node }) => getCurrentUser() !== null && isSupported(node),
	onInit: async () => defineSidebarTab(),
})
