// Bundles the app into app/build. React is bundled in (the /app page loads no WordPress scripts).
import * as esbuild from 'esbuild';
import { writeFileSync, mkdirSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';

const watch = process.argv.includes('--watch');
const options = {
  entryPoints: ['src/index.tsx'],
  bundle: true,
  outdir: 'build',
  entryNames: 'index',
  format: 'iife',
  target: ['es2020'],
  minify: !watch,
  sourcemap: watch ? 'inline' : false,
  define: { 'process.env.NODE_ENV': JSON.stringify(watch ? 'development' : 'production') },
  logLevel: 'info',
};

function writeAssetFile() {
  // Cache-busting version read by AppPage.php.
  const hash = createHash('sha1').update(readFileSync('build/index.js')).digest('hex').slice(0, 12);
  writeFileSync('build/index.asset.php', `<?php return ['dependencies' => [], 'version' => '${hash}'];\n`);
}

mkdirSync('build', { recursive: true });
if (watch) {
  const ctx = await esbuild.context({
    ...options,
    plugins: [{ name: 'asset', setup: (b) => b.onEnd((r) => { if (!r.errors.length) writeAssetFile(); }) }],
  });
  await ctx.watch();
} else {
  await esbuild.build(options);
  writeAssetFile();
}
