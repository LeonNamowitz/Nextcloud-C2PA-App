// Bundles src/init.ts into js/contentcredentials-init.mjs (loaded via Util::addInitScript).
import { build } from 'esbuild'

const dev = process.argv.includes('--dev')

await build({
	entryPoints: { 'contentcredentials-init': 'src/init.ts' },
	outdir: 'js',
	outExtension: { '.js': '.mjs' },
	bundle: true,
	format: 'esm',
	target: 'es2022',
	platform: 'browser',
	minify: !dev,
	sourcemap: true,
	legalComments: 'linked',
	loader: { '.svg': 'text' },
	define: { 'process.env.NODE_ENV': JSON.stringify(dev ? 'development' : 'production') },
	logLevel: 'info',
})
