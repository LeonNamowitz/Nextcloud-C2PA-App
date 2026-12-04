/**
 * SPDX-FileCopyrightText: 2026 Leon Namowitz
 * SPDX-License-Identifier: MIT
 */

import type { State } from './api.ts'

import { t } from '@nextcloud/l10n'
import ShieldAlert from '@mdi/svg/svg/shield-alert-outline.svg'
import ShieldCheck from '@mdi/svg/svg/shield-check-outline.svg'
import ShieldOff from '@mdi/svg/svg/shield-off-outline.svg'
import ShieldSearch from '@mdi/svg/svg/shield-search.svg'
import CloudQuestion from '@mdi/svg/svg/cloud-question.svg'
import { APP_ID } from './api.ts'

export { default as CertificateIcon } from '@mdi/svg/svg/certificate-outline.svg'
export { default as RobotIcon } from '@mdi/svg/svg/robot-outline.svg'

type Child = Node | string | null | undefined | false

/** Tiny DOM helper. Text is always inserted as text nodes, never as HTML. */
export function h(tag: string, attrs: Record<string, string | boolean | ((e: Event) => void)> = {}, ...children: (Child | Child[])[]): HTMLElement {
	const el = document.createElement(tag)
	for (const [key, value] of Object.entries(attrs)) {
		if (typeof value === 'function') {
			el.addEventListener(key.replace(/^on/, '').toLowerCase(), value)
		} else if (value === true) {
			el.setAttribute(key, '')
		} else if (value !== false) {
			el.setAttribute(key, value)
		}
	}
	for (const child of children.flat()) {
		if (child === null || child === undefined || child === false) {
			continue
		}
		el.append(child)
	}
	return el
}

/** Trusted, bundled SVG markup only. */
export function icon(svg: string, size = 20): HTMLElement {
	const span = document.createElement('span')
	span.className = 'cc-icon'
	span.setAttribute('aria-hidden', 'true')
	span.innerHTML = svg
	const el = span.querySelector('svg')
	el?.setAttribute('width', String(size))
	el?.setAttribute('height', String(size))
	el?.setAttribute('fill', 'currentColor')
	return span
}

export interface StateInfo {
	tone: 'success' | 'error' | 'warning' | 'neutral'
	icon: string
	/** short label for the file row badge, empty = no badge */
	badge: string
	title: string
	description: string
}

export function stateInfo(state: State | undefined): StateInfo {
	switch (state) {
	case 'trusted':
		return {
			tone: 'success',
			icon: ShieldCheck,
			badge: t(APP_ID, 'CR trusted'),
			title: t(APP_ID, 'Content Credentials trusted'),
			description: t(APP_ID, 'The manifest is intact, the signature is valid and the signer is on a configured trust list.'),
		}
	case 'valid':
		return {
			tone: 'success',
			icon: ShieldCheck,
			badge: t(APP_ID, 'CR'),
			title: t(APP_ID, 'Content Credentials valid'),
			description: t(APP_ID, 'The manifest is intact and its signature is cryptographically valid. The signer was not checked against a trust list, so this shows who signed, not whether they are trustworthy.'),
		}
	case 'well_formed':
		return {
			tone: 'warning',
			icon: ShieldSearch,
			badge: t(APP_ID, 'CR'),
			title: t(APP_ID, 'Content Credentials found'),
			description: t(APP_ID, 'A well-formed manifest was found, but it could not be fully validated.'),
		}
	case 'invalid':
		return {
			tone: 'error',
			icon: ShieldAlert,
			badge: t(APP_ID, 'CR invalid'),
			title: t(APP_ID, 'Content Credentials invalid'),
			description: t(APP_ID, 'The file carries Content Credentials, but validation failed. The file may have been modified after signing, or the manifest is damaged.'),
		}
	case 'remote':
		return {
			tone: 'warning',
			icon: CloudQuestion,
			badge: t(APP_ID, 'CR remote'),
			title: t(APP_ID, 'Remote Content Credentials'),
			description: t(APP_ID, 'The file points to a manifest stored on another server. It is not downloaded automatically, so it has not been checked yet.'),
		}
	case 'none':
		return {
			tone: 'neutral',
			icon: ShieldOff,
			badge: '',
			title: t(APP_ID, 'No Content Credentials'),
			description: t(APP_ID, 'No C2PA manifest was found in this file. This does not say anything about whether the content is authentic.'),
		}
	case 'too_large':
		return { tone: 'neutral', icon: ShieldOff, badge: '', title: t(APP_ID, 'File too large'), description: t(APP_ID, 'This file is larger than the configured scan limit.') }
	case 'unsupported':
		return { tone: 'neutral', icon: ShieldOff, badge: '', title: t(APP_ID, 'Format not supported'), description: t(APP_ID, 'The C2PA reader cannot read this variant of the file format.') }
	case 'unreadable':
		return { tone: 'warning', icon: ShieldSearch, badge: '', title: t(APP_ID, 'File could not be read'), description: t(APP_ID, 'The file could not be read in its format, so it was not checked for Content Credentials. It may be incomplete, damaged, or have the wrong file extension.') }
	case 'error':
		return { tone: 'warning', icon: ShieldAlert, badge: '', title: t(APP_ID, 'Scan failed'), description: t(APP_ID, 'The file could not be scanned. An administrator can find details in the Nextcloud log.') }
	default:
		return { tone: 'neutral', icon: ShieldSearch, badge: '', title: t(APP_ID, 'Not scanned yet'), description: t(APP_ID, 'This file has not been checked for Content Credentials yet.') }
	}
}

export function formatDate(value: string | number | undefined): string {
	if (value === undefined || value === '') {
		return ''
	}
	const date = typeof value === 'number' ? new Date(value * 1000) : new Date(value)
	return Number.isNaN(date.getTime()) ? String(value) : date.toLocaleString()
}

const STYLE = `
.cc-icon { display: inline-flex; line-height: 0; }
.cc-badge {
	display: inline-flex; align-items: center; gap: 2px;
	margin-inline: 4px; padding: 0 8px 0 4px; height: 24px; min-height: 24px;
	border: 1px solid currentColor; border-radius: var(--border-radius-pill, 12px);
	background: transparent; font-size: 12px; font-weight: 600; line-height: 22px; white-space: nowrap; cursor: pointer;
}
.cc-badge:hover, .cc-badge:focus-visible { background: var(--color-background-hover); outline: none; }
.cc-badge:focus-visible { box-shadow: 0 0 0 2px var(--color-main-text); }
.cc-badge .cc-ai { margin-inline-start: 4px; padding: 0 5px; border-radius: var(--border-radius-pill, 12px); background: var(--color-primary-element-light, var(--color-background-dark)); color: var(--color-primary-element-light-text, var(--color-main-text)); font-size: 11px; }
.cc-tone-success { color: var(--color-success-text, var(--color-success)); }
.cc-tone-error { color: var(--color-error-text, var(--color-error)); }
.cc-tone-warning { color: var(--color-warning-text, var(--color-warning)); }
.cc-tone-neutral { color: var(--color-text-maxcontrast); }

.cc-tab { padding: 8px 4px 24px; display: flex; flex-direction: column; gap: 16px; }
.cc-status { display: flex; gap: 12px; align-items: flex-start; padding: 12px; border-radius: var(--border-radius-large, 10px); background: var(--color-background-hover); }
.cc-status h3 { margin: 0 0 4px; font-size: 16px; font-weight: 600; color: var(--color-main-text); }
.cc-status p { margin: 0; color: var(--color-text-maxcontrast); }
.cc-ai-note { display: flex; gap: 8px; align-items: center; padding: 8px 12px; border-radius: var(--border-radius-large, 10px); background: var(--color-primary-element-light, var(--color-background-dark)); color: var(--color-primary-element-light-text, var(--color-main-text)); }
.cc-section h4 { margin: 0 0 6px; font-size: 14px; font-weight: 600; color: var(--color-main-text); }
.cc-dl { display: grid; grid-template-columns: minmax(90px, max-content) 1fr; gap: 4px 12px; margin: 0; padding: 0; }
.cc-dl dt, .cc-dl dd { margin: 0; padding: 0; text-align: start; font-weight: normal; line-height: 1.4; }
.cc-dl dt { color: var(--color-text-maxcontrast); }
.cc-dl dd { overflow-wrap: anywhere; }
.cc-list { margin: 0; padding: 0; list-style: none; display: flex; flex-direction: column; gap: 6px; }
.cc-list li { padding: 6px 8px; border-inline-start: 3px solid var(--color-border-dark, var(--color-border)); }
.cc-list li.cc-fail { border-color: var(--color-error); }
.cc-list .cc-sub { display: block; color: var(--color-text-maxcontrast); font-size: 13px; overflow-wrap: anywhere; }
.cc-raw summary { cursor: pointer; font-weight: 600; }
.cc-raw pre { max-height: 400px; overflow: auto; padding: 8px; font-size: 12px; background: var(--color-background-dark); border-radius: var(--border-radius, 4px); white-space: pre; }
.cc-footer { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; color: var(--color-text-maxcontrast); font-size: 13px; }
.cc-button { min-height: 34px; padding: 0 14px; border-radius: var(--border-radius-element, 8px); border: 1px solid var(--color-border-dark, var(--color-border)); background: var(--color-main-background); color: var(--color-main-text); cursor: pointer; }
.cc-button:hover:not(:disabled) { background: var(--color-background-hover); }
.cc-button:disabled { opacity: .6; cursor: progress; }
.cc-loading { color: var(--color-text-maxcontrast); }
.cc-section > .cc-sub { margin: 8px 0; color: var(--color-text-maxcontrast); }
.cc-tab button.cc-button.cc-button--primary { background: var(--color-primary-element); color: var(--color-primary-element-text); border-color: var(--color-primary-element); }
.cc-tab button.cc-button.cc-button--primary:hover:not(:disabled) { background: var(--color-primary-element-hover); }
.cc-error { margin: 8px 0 0; color: var(--color-error-text, var(--color-error)); }
`

export function injectStyle(): void {
	if (document.getElementById(`${APP_ID}-style`)) {
		return
	}
	const style = document.createElement('style')
	style.id = `${APP_ID}-style`
	style.textContent = STYLE
	document.head.append(style)
}
