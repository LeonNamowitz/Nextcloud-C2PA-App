/**
 * SPDX-FileCopyrightText: 2026 Leon Namowitz
 * SPDX-License-Identifier: MIT
 */

import type { INode } from '@nextcloud/files'
import type { Manifest, ManifestStore, Mode, Result, ValidationStatus } from './api.ts'

import { t } from '@nextcloud/l10n'
import { APP_ID, errorMessage, fetchResult, nodeState, remoteFetchEnabled } from './api.ts'
import { formatDate, h, icon, RobotIcon, stateInfo } from './ui.ts'

export const TAG_NAME = `${APP_ID}-sidebar-tab`

// IPTC digital source types for generative AI (plain 'algorithmicMedia' is not AI)
const AI_SOURCE_TYPES = ['trainedAlgorithmicMedia', 'compositeWithTrainedAlgorithmicMedia']

const ACTION_LABELS: Record<string, string> = {
	'c2pa.created': t(APP_ID, 'Created'),
	'c2pa.opened': t(APP_ID, 'Opened'),
	'c2pa.edited': t(APP_ID, 'Edited'),
	'c2pa.edited.metadata': t(APP_ID, 'Metadata edited'),
	'c2pa.placed': t(APP_ID, 'Placed content'),
	'c2pa.converted': t(APP_ID, 'Converted'),
	'c2pa.transcoded': t(APP_ID, 'Transcoded'),
	'c2pa.repackaged': t(APP_ID, 'Repackaged'),
	'c2pa.cropped': t(APP_ID, 'Cropped'),
	'c2pa.resized': t(APP_ID, 'Resized'),
	'c2pa.color_adjustments': t(APP_ID, 'Color adjustments'),
	'c2pa.filtered': t(APP_ID, 'Filtered'),
	'c2pa.drawing': t(APP_ID, 'Drawing'),
	'c2pa.removed': t(APP_ID, 'Removed content'),
	'c2pa.published': t(APP_ID, 'Published'),
	'c2pa.redacted': t(APP_ID, 'Redacted'),
}

function actionLabel(action: string): string {
	return ACTION_LABELS[action] ?? action.replace(/^c2pa\./, '').replace(/[._]/g, ' ').replace(/^./, (c) => c.toUpperCase())
}

function agentName(agent: unknown): string {
	if (typeof agent === 'string') {
		return agent
	}
	if (agent && typeof agent === 'object') {
		const { name, version } = agent as { name?: string, version?: string }
		return [name, version].filter(Boolean).join(' ')
	}
	return ''
}

function generator(manifest: Manifest): string {
	const info = manifest.claim_generator_info?.[0]
	if (info?.name) {
		return [info.name, info.version].filter(Boolean).join(' ')
	}
	return manifest.claim_generator ?? ''
}

function actionsOf(manifest: Manifest): { action: string, agent: string, when?: string, description?: string, sourceType?: string }[] {
	const out = []
	for (const assertion of manifest.assertions ?? []) {
		if (!assertion.label.startsWith('c2pa.actions')) {
			continue
		}
		for (const a of assertion.data?.actions ?? []) {
			out.push({
				action: String(a.action ?? ''),
				agent: agentName(a.softwareAgent),
				when: a.when,
				description: a.description ?? a.parameters?.description,
				sourceType: a.digitalSourceType,
			})
		}
	}
	return out
}

function isAi(manifest: Manifest): boolean {
	return actionsOf(manifest).some((a) => AI_SOURCE_TYPES.some((type) => a.sourceType?.endsWith('/' + type)))
}

function dl(rows: [string, string | undefined][]): HTMLElement | null {
	const filled = rows.filter(([, v]) => v)
	if (filled.length === 0) {
		return null
	}
	return h('dl', { class: 'cc-dl' }, filled.flatMap(([k, v]) => [h('dt', {}, k), h('dd', {}, v!)]))
}

function section(title: string, ...content: (HTMLElement | null)[]): HTMLElement | null {
	const body = content.filter(Boolean) as HTMLElement[]
	return body.length ? h('section', { class: 'cc-section' }, h('h4', {}, title), body) : null
}

function statusList(items: ValidationStatus[], cls = ''): HTMLElement {
	return h('ul', { class: 'cc-list' }, items.map((s) => h('li', { class: cls },
		h('code', {}, s.code),
		s.explanation ? h('span', { class: 'cc-sub' }, s.explanation) : null,
		s.url ? h('span', { class: 'cc-sub' }, s.url) : null,
	)))
}

function renderManifest(store: ManifestStore): HTMLElement[] {
	const active = store.manifests?.[store.active_manifest ?? '']
	if (!active) {
		return []
	}
	const sig = active.signature_info ?? {}
	const out: (HTMLElement | null)[] = []

	if (isAi(active)) {
		out.push(h('div', { class: 'cc-ai-note' }, icon(RobotIcon), t(APP_ID, 'The credentials state that this content was created or modified with generative AI.')))
	}

	out.push(section(t(APP_ID, 'About this content'), dl([
		[t(APP_ID, 'Title'), active.title],
		[t(APP_ID, 'Format'), active.format],
		[t(APP_ID, 'App or device'), generator(active)],
	])))

	out.push(section(t(APP_ID, 'Signature'), dl([
		[t(APP_ID, 'Issued by'), sig.issuer],
		[t(APP_ID, 'Signer'), sig.common_name],
		[t(APP_ID, 'Signed on'), formatDate(sig.time)],
		[t(APP_ID, 'Algorithm'), sig.alg],
	])))

	const actions = actionsOf(active)
	if (actions.length) {
		out.push(section(t(APP_ID, 'Actions'), h('ul', { class: 'cc-list' }, actions.map((a) => h('li', {},
			actionLabel(a.action),
			a.agent ? h('span', { class: 'cc-sub' }, t(APP_ID, 'with {agent}', { agent: a.agent })) : null,
			a.description ? h('span', { class: 'cc-sub' }, a.description) : null,
			a.when ? h('span', { class: 'cc-sub' }, formatDate(a.when)) : null,
		)))))
	}

	const ingredients = active.ingredients ?? []
	if (ingredients.length) {
		out.push(section(t(APP_ID, 'Ingredients'), h('ul', { class: 'cc-list' }, ingredients.map((ing) => {
			const failed = (ing.validation_results?.activeManifest?.failure ?? []).length > 0
			const parent = ing.active_manifest ? store.manifests?.[ing.active_manifest] : undefined
			return h('li', { class: failed ? 'cc-fail' : '' },
				ing.title ?? t(APP_ID, 'Untitled'),
				h('span', { class: 'cc-sub' }, [ing.format, ing.relationship].filter(Boolean).join(' · ')),
				parent ? h('span', { class: 'cc-sub' }, t(APP_ID, 'Has its own credentials: {generator}', { generator: generator(parent) || parent.label || '' })) : null,
			)
		}))))
	}

	const results = store.validation_results?.activeManifest
	const failures = results?.failure ?? []
	const untrusted = failures.filter((f) => f.code === 'signingCredential.untrusted')
	const realFailures = failures.filter((f) => f.code !== 'signingCredential.untrusted')
	out.push(section(t(APP_ID, 'Validation'),
		realFailures.length ? statusList(realFailures, 'cc-fail') : h('p', {}, t(APP_ID, 'No validation errors.')),
		untrusted.length ? h('p', { class: 'cc-sub' }, t(APP_ID, 'The signing certificate is not on a trust list (no trust list is configured).')) : null,
		(results?.informational ?? []).length ? h('details', {}, h('summary', {}, t(APP_ID, 'Informational ({count})', { count: String(results!.informational!.length) })), statusList(results!.informational!)) : null,
		(results?.success ?? []).length ? h('details', {}, h('summary', {}, t(APP_ID, 'Passed checks ({count})', { count: String(results!.success!.length) })), statusList(results!.success!)) : null,
	))

	const manifests = Object.entries(store.manifests ?? {})
	if (manifests.length > 1) {
		out.push(section(t(APP_ID, 'Manifest history ({count})', { count: String(manifests.length) }), h('ul', { class: 'cc-list' }, manifests.map(([label, m]) => h('li', {},
			label === store.active_manifest ? t(APP_ID, 'Active manifest') : (m.title ?? t(APP_ID, 'Ingredient manifest')),
			h('span', { class: 'cc-sub' }, [generator(m), m.signature_info?.issuer, formatDate(m.signature_info?.time)].filter(Boolean).join(' · ')),
		)))))
	}

	return out.filter(Boolean) as HTMLElement[]
}

class ContentCredentialsTab extends HTMLElement {
	private _node?: INode
	private _active = false
	private loadedFor?: string
	private loading = false
	private lastResult?: Result

	set node(node: INode | undefined) {
		this._node = node
		this.refresh()
	}

	get node(): INode | undefined {
		return this._node
	}

	set active(active: boolean) {
		this._active = active
		this.refresh()
	}

	get active(): boolean {
		return this._active
	}

	// set by the files app, unused here
	folder?: unknown
	view?: unknown

	connectedCallback(): void {
		this.refresh()
	}

	private key(node: INode): string {
		return `${node.fileid}:${node.attributes?.etag ?? node.mtime?.getTime() ?? ''}`
	}

	private refresh(): void {
		const node = this._node
		if (!node || !this.isConnected || !this._active || this.loading) {
			return
		}
		if (this.loadedFor !== this.key(node)) {
			void this.load(node, 'get')
		}
	}

	private async load(node: INode, mode: Mode): Promise<void> {
		this.loading = true
		this.loadedFor = this.key(node)
		const progress = {
			get: t(APP_ID, 'Loading Content Credentials…'),
			rescan: t(APP_ID, 'Scanning…'),
			remote: t(APP_ID, 'Downloading and verifying the remote manifest…'),
		}[mode]
		this.replaceChildren(h('div', { class: 'cc-tab' }, this.statusCard(mode === 'get' ? nodeState(node) : undefined, progress)))
		try {
			const result = await fetchResult(node, mode)
			this.lastResult = result
			if (this._node?.fileid === node.fileid) {
				this.render(node, result)
			}
		} catch (error) {
			console.error('[contentcredentials] request failed', error)
			if (mode === 'remote' && this.lastResult && this._node?.fileid === node.fileid) {
				this.render(node, this.lastResult, errorMessage(error) ?? t(APP_ID, 'Could not fetch the remote manifest.'))
			} else if (this._node?.fileid === node.fileid) {
				this.replaceChildren(h('div', { class: 'cc-tab' },
					this.statusCard('error', t(APP_ID, 'Could not load the Content Credentials for this file.')),
					this.footer(node, undefined),
				))
				this.loadedFor = undefined
			}
		} finally {
			this.loading = false
			// node may have changed while we were loading
			if (this._node && this._node.fileid !== node.fileid) {
				this.refresh()
			}
		}
	}

	private statusCard(state: Parameters<typeof stateInfo>[0], override?: string): HTMLElement {
		const info = stateInfo(state)
		return h('div', { class: 'cc-status' },
			h('span', { class: `cc-tone-${info.tone}` }, icon(info.icon, 32)),
			h('div', {}, h('h3', {}, info.title), h('p', {}, override ?? info.description)),
		)
	}

	private footer(node: INode, result: Result | undefined): HTMLElement {
		const scanned = result?.summary?.scanned
		const sdk = result?.summary?.sdk ?? result?.report?.sdk
		const button = h('button', {
			class: 'cc-button',
			type: 'button',
			onclick: () => {
				(button as HTMLButtonElement).disabled = true
				void this.load(node, 'rescan')
			},
		}, t(APP_ID, 'Scan again'))
		return h('div', { class: 'cc-footer' },
			h('span', {}, scanned ? t(APP_ID, 'Checked {date}', { date: formatDate(scanned) }) + (sdk ? ` · ${sdk}` : '') : ''),
			button,
		)
	}

	private remoteSection(node: INode, result: Result, url: string, error?: string): HTMLElement | null {
		const fetched = result.summary?.fetched ?? result.report?.remote_fetched
		const parts: (HTMLElement | null)[] = [dl([
			[t(APP_ID, 'Location'), url],
			[t(APP_ID, 'Fetched'), fetched ? formatDate(fetched) : undefined],
		])]
		if (result.state === 'remote') {
			if (remoteFetchEnabled()) {
				const button = h('button', {
					class: 'cc-button cc-button--primary',
					type: 'button',
					onclick: () => {
						(button as HTMLButtonElement).disabled = true
						void this.load(node, 'remote')
					},
				}, t(APP_ID, 'Fetch remote manifest'))
				parts.push(
					h('p', { class: 'cc-sub' }, t(APP_ID, 'This downloads the manifest from {host} and checks it against the file. Your Nextcloud server will contact that host.', { host: hostOf(url) })),
					button,
				)
			} else {
				parts.push(h('p', { class: 'cc-sub' }, t(APP_ID, 'Fetching remote manifests is disabled by your administrator.')))
			}
		}
		if (error) {
			parts.push(h('p', { class: 'cc-error', role: 'alert' }, error))
		}
		return section(t(APP_ID, 'Remote manifest'), ...parts)
	}

	private render(node: INode, result: Result, error?: string): void {
		const report = result.report
		const store = report?.manifest_store
		const children: (HTMLElement | null)[] = [this.statusCard(result.state)]

		if (report?.remote_url) {
			children.push(this.remoteSection(node, result, report.remote_url, error))
		}
		// not for 'error': its message is meant for the admin log and may contain server paths
		if ((result.state === 'invalid' || result.state === 'unreadable') && report?.message && !store) {
			children.push(section(t(APP_ID, 'Details'), h('p', {}, report.message)))
		}
		if (store) {
			children.push(...renderManifest(store))
			children.push(h('details', { class: 'cc-raw' },
				h('summary', {}, t(APP_ID, 'Raw manifest')),
				h('pre', {}, JSON.stringify(store, null, 2)),
			))
		}
		children.push(this.footer(node, result))
		this.replaceChildren(h('div', { class: 'cc-tab' }, children))
	}
}

function hostOf(url: string): string {
	try {
		return new URL(url).host
	} catch {
		return url
	}
}

export function defineSidebarTab(): void {
	if (!customElements.get(TAG_NAME)) {
		customElements.define(TAG_NAME, ContentCredentialsTab)
	}
}
