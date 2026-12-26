"""Rewrite a PDF with a standard cross-reference table for local FPDI processing."""

import sys

from pypdf import PdfReader, PdfWriter


def main() -> None:
    source, destination = sys.argv[1:]
    with open(source, "rb") as input_file:
        reader = PdfReader(input_file)
        if reader.is_encrypted or not 1 <= len(reader.pages) <= 100:
            raise ValueError("PDF cannot be processed automatically")
        writer = PdfWriter()
        writer.append(reader, import_outline=False)
        with open(destination, "wb") as output_file:
            writer.write(output_file)


if __name__ == "__main__":
    main()
