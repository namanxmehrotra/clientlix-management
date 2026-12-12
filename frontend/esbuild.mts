import { fileURLToPath } from 'url';
import { dirname, resolve } from 'path';
import {
  buildCssFile,
  buildJsFile,
  ensureDir,
  sharedLoaders,
  writeAssetManifest,
} from './tools/esbuild-helpers.mts';

const __dirname = dirname(fileURLToPath(import.meta.url));
const rootDir = resolve(__dirname, '..');
const outputDir = resolve(rootDir, 'src/public/assets');
const nodeModulesDir = resolve(rootDir, 'node_modules');
const isProduction = process.env.NODE_ENV === 'production';

async function build() {
  await ensureDir(resolve(outputDir, 'js'));
  await ensureDir(resolve(outputDir, 'css'));
  await ensureDir(resolve(outputDir, 'editor'));

  await buildJsFile({
    entryPoint: resolve(__dirname, 'core/clientlix.ts'),
    outfile: resolve(outputDir, 'js/clientlix.js'),
    isProduction,
    drop: [],
  });

  await buildJsFile({
    entryPoint: resolve(__dirname, 'core/api.ts'),
    outfile: resolve(outputDir, 'js/api.js'),
    isProduction,
    drop: [],
  });

  await buildJsFile({
    entryPoint: resolve(__dirname, 'editor/ckeditor.ts'),
    outfile: resolve(outputDir, 'editor/ckeditor.js'),
    isProduction,
    drop: [],
    loader: {
      ...sharedLoaders,
      '.svg': 'dataurl',
    },
  });

  await buildCssFile({
    entryPoint: resolve(__dirname, 'styles/markdown.css'),
    outfile: resolve(outputDir, 'css/markdown.css'),
    nodeModulesDir,
    isProduction,
  });

  await buildCssFile({
    entryPoint: resolve(__dirname, 'styles/loader.css'),
    outfile: resolve(outputDir, 'css/loader.css'),
    nodeModulesDir,
    isProduction,
  });

  await buildCssFile({
    entryPoint: resolve(__dirname, 'styles/tooltip.css'),
    outfile: resolve(outputDir, 'css/tooltip.css'),
    nodeModulesDir,
    isProduction,
  });

  const manifest = {
    'js/clientlix.js': '/assets/js/clientlix.js',
    'js/api.js': '/assets/js/api.js',
    'css/markdown.css': '/assets/css/markdown.css',
    'css/loader.css': '/assets/css/loader.css',
    'css/tooltip.css': '/assets/css/tooltip.css',
    'editor/ckeditor.js': '/assets/editor/ckeditor.js',
    'editor/ckeditor.css': '/assets/editor/ckeditor.css',
  };

  await writeAssetManifest(outputDir, manifest);
}

build().catch((error) => {
  console.error('Core frontend build failed:', error);
  process.exit(1);
});
