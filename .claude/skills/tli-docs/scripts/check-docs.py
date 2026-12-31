"""
Checks the project's docs/*.md against what they point to. Run with `python3 -I`, from anywhere:

  check-docs.py             every doc
  check-docs.py FILE…       only those

It looks for what rots without anyone noticing: a link to a file of the repository that no longer exists at that path,
a link to a section (`#…`) whose heading was reworded, and a title that doesn't link to the document itself the way the
others do. It reads files of the working tree only: no network. Exit code 1 when something is found.
"""
import glob, os, re, sys, unicodedata
from urllib.parse import unquote

PROJECT_DIR = os.path.abspath(os.path.join(os.path.dirname(os.path.realpath(__file__)), '..', '..', '..', '..'))
REPOSITORY = 'https://github.com/TurboLabIt/TurboLab.it/'
LINK = re.compile(re.escape(REPOSITORY) + r'(?:blob|tree)/main/([^\s)\]>"\'#?]+)')
# to a section of another document, or of the same one
SECTION = re.compile(r'\]\((?:' + re.escape(REPOSITORY) + r'blob/main/([^\s)#]+\.md))?#([^\s)]+)\)')


def sections(path: str) -> set:
    """The anchors GitHub gives to a document's headings: "## 🔗 Vedi anche" is #-vedi-anche."""
    anchors, times, in_code = set(), {}, False
    with open(path, encoding='utf-8') as f:
        for line in f:
            in_code ^= line.lstrip().startswith('```')
            heading = None if in_code else re.match(r'#{1,6} +(.+)', line)
            if heading:
                text = re.sub(r'\[([^]]*)\]\([^)]*\)', r'\1', heading.group(1)).strip().lower()
                # "Mn": the invisible half of ⚠️, which GitHub keeps
                anchor = ''.join(c for c in text if c.isalnum() or c in ' -_' or unicodedata.category(c) == 'Mn')
                anchor = anchor.replace(' ', '-')
                times[anchor] = times.get(anchor, 0) + 1
                anchors.add(anchor if times[anchor] == 1 else f"{anchor}-{times[anchor] - 1}")
    return anchors


def check(path: str) -> list:
    name = os.path.relpath(path, PROJECT_DIR)
    with open(path, encoding='utf-8') as f:
        lines = f.read().split('\n')
    problems = []

    title = re.fullmatch(r'# \[(.+)\]\((\S+)\)', lines[0].strip())
    if not title:
        problems.append((1, "the first line isn't `# [Title](link to this document on GitHub)`"))
    elif title.group(2) != f"{REPOSITORY}blob/main/{name}":
        problems.append((1, f"the title links to {title.group(2)}, not to this document"))

    for number, line in enumerate(lines, 1):
        for target in LINK.findall(line):
            target = target.rstrip('.,;:')
            # a link may name a file that only exists where it is used (local or generated): say which, don't guess
            if not os.path.exists(os.path.join(PROJECT_DIR, target)):
                problems.append((number, f"links to {target}, which isn't in the repository"))
        for target, anchor in SECTION.findall(line):
            document = os.path.join(PROJECT_DIR, target) if target else path
            if os.path.isfile(document) and unquote(anchor) not in sections(document):
                problems.append((number, f"links to #{anchor}, which isn't a section of {target or name}"))
    return problems


def main() -> None:
    if sys.argv[1:] in (['-h'], ['--help']):
        print(__doc__.strip())
        return
    files = [os.path.abspath(arg) for arg in sys.argv[1:]] or sorted(glob.glob(os.path.join(PROJECT_DIR, 'docs', '*.md')))
    total = 0
    for path in files:
        if not os.path.isfile(path):
            print(f"FAILED: no such file: {path}", file=sys.stderr)
            sys.exit(2)
        for number, problem in check(path):
            total += 1
            print(f"{os.path.relpath(path, PROJECT_DIR)}:{number}: {problem}")
    print(f"{len(files)} document(s) checked: " + (f"{total} problem(s)" if total else "titles and links are in order"))
    sys.exit(1 if total else 0)


if __name__ == '__main__':
    main()
