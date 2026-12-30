FROM python@sha256:2dafa4c95926379dcc636436837cce19e084c7c42cf65f141e011529febca06e
WORKDIR /app
COPY --chmod=0444 feedback.py /app/feedback.py
USER 65532:65532
EXPOSE 8876
ENTRYPOINT ["python","-I","-B","/app/feedback.py"]
CMD ["serve","--bind","0.0.0.0"]
