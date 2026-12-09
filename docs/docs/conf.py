# Configuration file for the Sphinx documentation builder.

import os

# -- Project information

project = 'Yokai Batch'
copyright = '2019, Yann Eugoné'
author = 'Yann Eugoné'

# Read the Docs provides the name of the version being built (0.x, 1.x...), see
# https://docs.readthedocs.com/platform/stable/reference/environment-variables.html
version = os.environ.get('READTHEDOCS_VERSION_NAME', 'dev')
release = version

# -- General configuration

extensions = [
    'sphinx.ext.duration',
    'sphinx.ext.doctest',
    'sphinx.ext.autodoc',
    'sphinx.ext.autosummary',
    'sphinx.ext.intersphinx',
]

intersphinx_mapping = {
    'python': ('https://docs.python.org/3/', None),
    'sphinx': ('https://www.sphinx-doc.org/en/master/', None),
}
intersphinx_disabled_domains = ['std']

templates_path = ['_templates']

html_static_path = ['_static']

html_css_files = [
    'styles/custom.css',
]

# -- Options for HTML output

html_theme = 'sphinx_rtd_theme'

# Canonical URL, provided by Read the Docs, see
# https://docs.readthedocs.com/platform/stable/intro/sphinx.html
html_baseurl = os.environ.get('READTHEDOCS_CANONICAL_URL', '/')

# Version and language selectors rely on Read the Docs Addons, see
# https://sphinx-rtd-theme.readthedocs.io/en/stable/configuring.html
html_theme_options = {
    'flyout_display': 'hidden',
    'version_selector': True,
    'language_selector': True,
}

# "Edit on GitHub" links, to the monorepo where the documentation is edited.
# The git branch is provided by Read the Docs, see
# https://docs.readthedocs.com/platform/stable/reference/environment-variables.html
html_context = {
    'display_github': True,
    'github_user': 'yokai-php',
    'github_repo': 'batch-src',
    'github_version': os.environ.get('READTHEDOCS_GIT_IDENTIFIER', '1.x'),
    'conf_py_path': '/docs/docs/',
}

# -- Options for EPUB output

epub_show_urls = 'footnote'
