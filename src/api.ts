/**
 * SPDX-FileCopyrightText: 2026 Leon Namowitz
 * SPDX-License-Identifier: MIT
 */

import type { INode } from '@nextcloud/files'

import axios from '@nextcloud/axios'
import { emit } from '@nextcloud/event-bus'
import { loadState } from '@nextcloud/initial-state'
import { generateOcsUrl } from '@nextcloud/router'

export const APP_ID = 'contentcredentials'
export const ATTR_STATE = 'metadata-c2pa-state'
export const ATTR_SUMMARY = 'metadata-c2pa-summary'

export type State = 'trusted' | 'valid' | 'invalid' | 'well_formed' | 'none' | 'remote' | 'unsupported' | 'unreadable' | 'error' | 'too_large'

export interface Summary {
	v: number
	state: State
	etag: string
	scanned: number
	sdk?: string
	remote?: string
	/** unix time the remote manifest was fetched (on user request) */
	fetched?: number
	manifests?: number
	issuer?: string
	signer?: string
	signed?: string
	title?: string
	generator?: string
	ai?: boolean
	failures?: string[]
}

export interface ValidationStatus {
	code: string
	url?: string
	explanation?: string
}

export interface Manifest {
	label?: string
	title?: string
	format?: string
	claim_generator?: string
	claim_generator_info?: { name?: string, version?: string }[]
	signature_info?: { alg?: string, issuer?: string, common_name?: string, time?: string, cert_serial_number?: string }
	assertions?: { label: string, data?: any }[]
	ingredients?: {
		title?: string
		format?: string
		relationship?: string
		active_manifest?: string
		validation_results?: { activeManifest?: { failure?: ValidationStatus[] } }
	}[]
}

export interface ManifestStore {
	active_manifest?: string
	manifests?: Record<string, Manifest>
	validation_state?: string
	validation_results?: {
		activeManifest?: { success?: ValidationStatus[], informational?: ValidationStatus[], failure?: ValidationStatus[] }
	}
}

export interface Report {
	state: State
	sdk?: string
	message?: string
	remote_url?: string
	remote_fetched?: number
	embedded?: boolean
	manifest_store?: ManifestStore
}

export interface Result {
	state: State
	summary: Summary
	report: Report | null
}

let mimetypes: string[] | null = null

export function isSupported(node: INode): boolean {
	if (node.type !== 'file') {
		return false
	}
	mimetypes ??= loadState<string[]>(APP_ID, 'mimetypes', [])
	return mimetypes.includes((node.mime ?? '').toLowerCase())
}

export function nodeState(node: INode): State | undefined {
	const state = node.attributes?.[ATTR_STATE]
	return typeof state === 'string' && state !== '' ? (state as State) : undefined
}

export function nodeSummary(node: INode): Summary | undefined {
	const raw = node.attributes?.[ATTR_SUMMARY]
	if (typeof raw !== 'string' || raw === '') {
		return undefined
	}
	try {
		return JSON.parse(raw) as Summary
	} catch {
		return undefined
	}
}

export function remoteFetchEnabled(): boolean {
	return loadState<boolean>(APP_ID, 'remote_fetch', false)
}

export type Mode = 'get' | 'rescan' | 'remote'

/** User-facing message of a failed OCS request, if the server sent one. */
export function errorMessage(error: unknown): string | undefined {
	const message = (error as { response?: { data?: { ocs?: { data?: { message?: unknown } } } } })?.response?.data?.ocs?.data?.message
	return typeof message === 'string' ? message : undefined
}

export async function fetchResult(node: INode, mode: Mode = 'get'): Promise<Result> {
	const suffix = { get: '', rescan: '/scan', remote: '/remote' }[mode]
	const url = generateOcsUrl('apps/contentcredentials/api/v1/files/{fileId}' + suffix, { fileId: node.fileid })
	const headers = { 'OCS-APIRequest': 'true' }
	const response = mode === 'get'
		? await axios.get(url, { headers })
		: await axios.post(url, null, { headers })
	const result = response.data.ocs.data as Result

	// keep the file list badge in sync with what the sidebar just learned
	const previous = nodeSummary(node)
	if (nodeState(node) !== result.state || previous?.etag !== result.summary.etag || previous?.fetched !== result.summary.fetched) {
		node.update({
			[ATTR_STATE]: result.state,
			[ATTR_SUMMARY]: JSON.stringify(result.summary),
		})
		emit('files:node:updated', node)
	}
	return result
}
